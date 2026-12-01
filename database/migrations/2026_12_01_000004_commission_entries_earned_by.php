<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who did the work behind an agent's commission entry (commission_entries.earned_by_agent_id).
 * - agent / sale: the agent responsible for the unit or sale. It differs from agent_id when a team is paid
 *   through its lead or agency (the lead is paid; the sub-agent did the work).
 * - primary_on_delegated: the sub-agent the unit was delegated to (the lead earns on their work).
 * Backfilled from what the entries already record: the pay-through note, and the sub-agent's entry on the
 * same payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('commission_entries')) {
            return;
        }
        if (!Schema::hasColumn('commission_entries', 'earned_by_agent_id')) {
            Schema::table('commission_entries', function (Blueprint $table) {
                $table->unsignedBigInteger('earned_by_agent_id')->nullable()->after('agent_id');
                $table->index(['earned_by_agent_id', 'collected_on']);
            });
        }

        $worker = function ($entry): ?int {
            $breakdown = is_array($entry->breakdown) ? $entry->breakdown : (json_decode((string) $entry->breakdown, true) ?: []);
            return isset($breakdown['earned_by_agent_id']) ? (int) $breakdown['earned_by_agent_id'] : ($entry->agent_id ? (int) $entry->agent_id : null);
        };

        // The agent's own and sale entries first, so the lead's entries can look up the sub-agent's.
        DB::table('commission_entries')->where('beneficiary_type', 'agent')->whereIn('entitlement', ['agent', 'sale'])->whereNull('earned_by_agent_id')
            ->orderBy('id')->chunkById(500, function ($entries) use ($worker) {
                foreach ($entries as $entry) {
                    DB::table('commission_entries')->where('id', $entry->id)->update(['earned_by_agent_id' => $worker($entry)]);
                }
            });

        DB::table('commission_entries')->where('beneficiary_type', 'agent')->where('entitlement', 'primary_on_delegated')->whereNull('earned_by_agent_id')
            ->orderBy('id')->chunkById(500, function ($entries) {
                foreach ($entries as $entry) {
                    $sibling = $entry->allocation_id
                        ? DB::table('commission_entries')->where('allocation_id', $entry->allocation_id)->where('kind', $entry->kind)->where('entitlement', 'agent')->value('earned_by_agent_id')
                        : null;
                    if ($sibling) {
                        DB::table('commission_entries')->where('id', $entry->id)->update(['earned_by_agent_id' => $sibling]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('commission_entries', 'earned_by_agent_id')) {
            Schema::table('commission_entries', function (Blueprint $table) {
                $table->dropIndex(['earned_by_agent_id', 'collected_on']);
                $table->dropColumn('earned_by_agent_id');
            });
        }
    }
};
