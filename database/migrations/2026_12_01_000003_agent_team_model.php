<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How a lead's commission on their team's units works (agents.team_model):
 * - shared: one rate shared with the sub-agent (the sub-agent's part is their split) — the default for new teams;
 * - override: each sub-agent earns their own commission and the lead earns their rate on top.
 * Leads that existed before teams were introduced earned an override on top, so they keep it: an existing
 * arrangement never changes silently.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('agents', 'team_model')) {
            Schema::table('agents', fn (Blueprint $table) => $table->string('team_model', 10)->default('shared'));
        }
        DB::table('agents')->where('has_team', true)->update(['team_model' => 'override']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('agents', 'team_model')) {
            Schema::table('agents', fn (Blueprint $table) => $table->dropColumn('team_model'));
        }
    }
};
