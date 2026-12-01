<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lead agents and agencies with their own teams (2026-12-01):
 * - agents.has_team: this agent or agency has sub-agents and, when they sign in, adds and manages them;
 * - agents.team_split_pct: the share of the lead's commission on a team member's units that goes to the team
 *   member, unless set for that person (a "team_share" commission agreement);
 * - business_roles.agent_id: a role a lead built for their team (only rights the lead holds; the owner sees it).
 * Agents who already have sub-agents are marked as having a team.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            if (!Schema::hasColumn('agents', 'has_team')) {
                $table->boolean('has_team')->default(false);
            }
            if (!Schema::hasColumn('agents', 'team_split_pct')) {
                $table->decimal('team_split_pct', 5, 2)->default(50);
            }
        });
        if (!Schema::hasColumn('business_roles', 'agent_id')) {
            Schema::table('business_roles', function (Blueprint $table) {
                $table->foreignId('agent_id')->nullable()->constrained('agents')->nullOnDelete();
            });
        }
        $leads = DB::table('agents')->whereNotNull('reports_to_agent_id')->distinct()->pluck('reports_to_agent_id');
        DB::table('agents')->whereIn('id', $leads)->update(['has_team' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('business_roles', 'agent_id')) {
            Schema::table('business_roles', function (Blueprint $table) {
                $table->dropForeign(['agent_id']);
                $table->dropColumn('agent_id');
            });
        }
        Schema::table('agents', function (Blueprint $table) {
            $table->dropColumn(['has_team', 'team_split_pct']);
        });
    }
};
