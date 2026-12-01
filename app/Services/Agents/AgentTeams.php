<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\CommissionAgreement;
use App\Services\Commission\CommissionAgreementService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lead agents and agencies with their own teams (one level: a lead's sub-agents have no sub-agents).
 *
 * Money follows two choices of the lead, both kept with the date they took effect so commission is worked out by
 * the rule in force on the day rent was collected:
 * - who is paid for the team's work: each sub-agent ("agents"), or the lead/agency ("lead"), which then pays its
 *   people itself (agent_team_pay_rules);
 * - each sub-agent's share of the lead's commission on the units the lead gives them: the lead's default split
 *   (agents.team_split_pct) unless set for that person (a "team_share" commission agreement). The company never
 *   pays more than the lead's rate on those units (see CommissionLedgerService, share of pool).
 */
class AgentTeams
{
    public const PAYS_TO = ['agents' => 'Each sub-agent', 'lead' => 'The agency or lead, who pays their people'];

    /** @var array<string, bool> per database connection */
    private static array $ready = [];

    public function __construct(private CommissionAgreementService $agreements)
    {
    }

    /** Installs that have not run the agent teams migration (and minimal test schemas) have no team rules. */
    private static function ready(): bool
    {
        $connection = DB::connection()->getName();

        return self::$ready[$connection] ??= \Illuminate\Support\Facades\Schema::hasTable('agent_team_pay_rules');
    }

    /** Who is paid for the team's work on a date: "agents" (default) or "lead". */
    public function paysTo(int $leadId, $date): string
    {
        if (!self::ready()) {
            return 'agents';
        }

        return DB::table('agent_team_pay_rules')->where('agent_id', $leadId)
            ->whereDate('effective_from', '<=', Carbon::parse($date)->toDateString())
            ->orderByDesc('effective_from')->orderByDesc('id')->value('pays_to') ?? 'agents';
    }

    /** Change who is paid for the team's work, from today (earlier commission stays as recorded). */
    public function setPaysTo(Agent $lead, string $paysTo): void
    {
        if (!isset(self::PAYS_TO[$paysTo])) {
            throw ValidationException::withMessages(['team_pays_to' => 'Choose who is paid for the team\'s work.']);
        }
        if ($this->paysTo($lead->id, today()) === $paysTo) {
            return;
        }
        DB::table('agent_team_pay_rules')->insert([
            'agent_id' => $lead->id, 'pays_to' => $paysTo, 'effective_from' => today()->toDateString(),
            'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Who receives commission earned by this agent's work on a date: the agent, or their lead when the lead's
     * team is paid through the lead.
     */
    public function payeeFor(int $agentId, $date): int
    {
        $leadId = Agent::withTrashed()->whereKey($agentId)->value('reports_to_agent_id');

        return $leadId && $this->paysTo((int) $leadId, $date) === 'lead' ? (int) $leadId : $agentId;
    }

    /** A sub-agent's share (%) of their lead's commission on the units the lead gives them, on a date. */
    public function splitFor(int $subAgentId, $date): ?float
    {
        if (!self::ready()) {
            return null;
        }
        $sub = Agent::withTrashed()->find($subAgentId, ['id', 'reports_to_agent_id', 'created_by']);
        if (!$sub || !$sub->reports_to_agent_id) {
            return null;
        }
        $own = CommissionAgreement::query()->where('business_id', $sub->created_by)->where('entitlement', 'team_share')
            ->where('scope', 'agent')->where('agent_id', $subAgentId)->activeOn($date)->latest('effective_from')->latest('id')->first();
        if ($own) {
            return (float) $own->rate;
        }

        return (float) (Agent::withTrashed()->whereKey($sub->reports_to_agent_id)->value('team_split_pct') ?? 50);
    }

    /** Set one sub-agent's share of the lead's commission, from today (a new version; history is kept). */
    public function setSplit(Agent $sub, float $pct, ?string $reason = null): void
    {
        if ($pct < 0 || $pct > 100) {
            throw ValidationException::withMessages(['split' => 'The share must be between 0 and 100%.']);
        }
        $current = CommissionAgreement::query()->where('business_id', $sub->created_by)->where('entitlement', 'team_share')
            ->where('scope', 'agent')->where('agent_id', $sub->id)->whereNull('effective_to')->latest('effective_from')->latest('id')->first();
        if ($current && abs((float) $current->rate - $pct) < 0.005) {
            return;
        }
        $today = today()->toDateString();
        if ($current && $current->effective_from->toDateString() >= $today) {
            $current->update(['rate' => $pct]);
        } else {
            if ($current) {
                $this->agreements->end($current, today()->subDay()->toDateString());
            }
            CommissionAgreement::create([
                'business_id' => $sub->created_by, 'name' => 'Share of the lead\'s commission', 'scope' => 'agent', 'agent_id' => $sub->id,
                'entitlement' => 'team_share', 'method' => 'percent_collected', 'rate' => $pct, 'sharing' => 'separate',
                'funding' => 'company_fee', 'applies_to' => ['rent'], 'effective_from' => $today, 'replaces_id' => $current?->id,
                'change_reason' => $reason ?? ($current ? 'Changed by the lead' : 'Set by the lead'), 'created_by' => auth()->id(),
            ]);
        }
        $this->agreements->forgetCache();
    }

    /**
     * An agent's team terms on a date, in words and figures, for dashboards, statements and reports:
     * - lead: their rate on the team's units, shared or on top, the default share and who is paid;
     * - sub: their lead, their share of the lead's rate (shared) or own commission (on top), and who is paid;
     * - null: no team.
     */
    public function termsFor(Agent $agent, $date = null, bool $you = true): ?array
    {
        $date ??= today();
        // Worded for the agent themselves ("you") or for someone else looking at them ("they").
        [$sub, $poss, $Sub, $obj] = $you ? ['you', 'your', 'You', 'you'] : ['they', 'their', 'They', 'them'];
        $pct = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, '.', ''), '0'), '.') . '%';
        if ($agent->has_team && !$agent->reports_to_agent_id) {
            $shared = $agent->sharesWithTeam();
            $paysTo = $this->paysTo($agent->id, $date);
            return [
                'role' => 'lead', 'shared' => $shared, 'pays_to' => $paysTo, 'rate' => (float) $agent->override_rate,
                'split' => $shared ? (float) $agent->team_split_pct : null,
                'summary' => $shared
                    ? $pct($agent->override_rate) . " of rent collected on units {$sub} give {$poss} team, shared with the sub-agent (" . $pct($agent->team_split_pct) . ' to the sub-agent by default).'
                    : $pct($agent->override_rate) . " of rent collected on units {$sub} give {$poss} team, on top of what each sub-agent earns.",
                'paid' => $paysTo === 'lead' ? ucfirst($poss) . " team's commission is paid to {$obj}, and {$sub} pay {$poss} people." : 'Each sub-agent is paid their own commission.',
            ];
        }
        if ($agent->reports_to_agent_id && ($lead = Agent::withTrashed()->find($agent->reports_to_agent_id))) {
            $shared = $lead->sharesWithTeam();
            $split = $shared ? (float) ($this->splitFor($agent->id, $date) ?? $lead->team_split_pct) : null;
            $paysTo = $this->paysTo($lead->id, $date);
            return [
                'role' => 'sub', 'shared' => $shared, 'pays_to' => $paysTo, 'lead_id' => $lead->id, 'lead' => $lead->display_name,
                'rate' => (float) $lead->override_rate, 'split' => $split,
                'effective' => $shared ? round((float) $lead->override_rate * $split / 100, 3) : null,
                'summary' => $shared
                    ? 'On units ' . $lead->display_name . " gives {$obj}: " . $pct($split) . ' of ' . $lead->display_name . "'s " . $pct($lead->override_rate) . ' = ' . $pct((float) $lead->override_rate * $split / 100) . ' of rent collected.'
                    : "{$Sub} earn {$poss} own commission; " . $lead->display_name . ' earns ' . $pct($lead->override_rate) . ' on top.',
                'paid' => $paysTo === 'lead' ? ucfirst($poss) . ' commission is paid to ' . $lead->display_name . ", who pays {$obj}." : ucfirst($poss) . " commission is paid to {$obj}.",
            ];
        }

        return null;
    }

    /** Agents who can have sub-agents put under them: active leads and agencies of the business. */
    public function leads(int $ownerId)
    {
        return Agent::query()->where('created_by', $ownerId)->where('has_team', true)->whereNull('reports_to_agent_id')
            ->where('is_active', true)->orderBy('company_name')->orderBy('first_name')->get();
    }

    /** One level only: a lead cannot report to anyone, and a sub-agent cannot lead a team. */
    public function assertPlacement(Agent $agent, ?int $leadId, bool $hasTeam): void
    {
        if ($hasTeam && $leadId) {
            throw ValidationException::withMessages(['reports_to_agent_id' => 'An agent with their own sub-agents cannot also be someone\'s sub-agent.']);
        }
        if ($leadId) {
            $lead = Agent::where('created_by', $agent->created_by ?: business_owner_id())->whereKey($leadId)->first();
            if (!$lead || !$lead->has_team || $lead->reports_to_agent_id || (int) $leadId === (int) $agent->id) {
                throw ValidationException::withMessages(['reports_to_agent_id' => 'Choose an agent or agency that has sub-agents.']);
            }
        }
        if (!$hasTeam && $agent->exists && Agent::where('reports_to_agent_id', $agent->id)->exists()) {
            throw ValidationException::withMessages(['has_team' => 'This agent still has sub-agents. Move them to another lead first.']);
        }
    }
}
