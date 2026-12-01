<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Agent setup rework (2026-12-01):
 * - Agents → Settings is gone: its departments, agent roles and work locations only labelled agents, so the
 *   tables and the agents' links to them are dropped, with the unused "reporting manager" (an agent's lead is
 *   reports_to_agent_id).
 * - An agency or lead agent chooses who is paid for their team's work: each agent, or the agency/lead. The
 *   choice is kept with the date it took effect, so commission is worked out by the rule in force on the day
 *   the rent was collected (agent_team_pay_rules).
 * - Agencies were saved with the last name "Agency" as a placeholder; their name is the company name.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agents')) {
            foreach (['department_id', 'role_id', 'work_location_id', 'reporting_manager_id'] as $column) {
                if (Schema::hasColumn('agents', $column)) {
                    // Its foreign key and indexes first (SQLite will not drop a column that still has them).
                    foreach (Schema::getForeignKeys('agents') as $foreign) {
                        if ($foreign['columns'] === [$column]) {
                            Schema::table('agents', fn (Blueprint $table) => $table->dropForeign($foreign['name'] ?: [$column]));
                        }
                    }
                    foreach (Schema::getIndexes('agents') as $index) {
                        if (!$index['primary'] && in_array($column, $index['columns'], true)) {
                            Schema::table('agents', fn (Blueprint $table) => $table->dropIndex($index['name']));
                        }
                    }
                    Schema::table('agents', fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
            DB::table('agents')->where('agent_type', 'agency')->where('last_name', 'Agency')->update(['last_name' => '']);
        }
        Schema::dropIfExists('agent_roles');
        Schema::dropIfExists('agent_work_locations');
        Schema::dropIfExists('agent_departments');

        if (!Schema::hasTable('agent_team_pay_rules')) {
            Schema::create('agent_team_pay_rules', function (Blueprint $table) {
                $table->id();
                $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
                $table->string('pays_to', 10); // agents | lead
                $table->date('effective_from');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['agent_id', 'effective_from']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_team_pay_rules');
    }
};
