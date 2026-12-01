<?php

namespace App\Services\Reports\Reports;

use App\Models\Agent;
use App\Models\User;
use App\Services\Agents\AgentProfileService;
use App\Services\Commission\AgentCommissionService;
use App\Services\Reports\Report;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportResult;

/**
 * One agent's commission statement for a period, from the commission ledger (AgentCommissionService::statement):
 * rent collected on their units, their team (a lead's part on units given to sub-agents, and sub-agents'
 * commission paid through the lead), commission paid to their lead, sales, period commission, clawbacks and
 * payouts. Every agent can open and download their own; a lead also their sub-agents'; people who manage
 * agents any agent's.
 */
class CommissionStatementReport extends Report
{
    public function __construct(private AgentCommissionService $commission)
    {
    }

    public function key(): string { return 'commission-statement'; }
    public function title(): string { return 'Commission statement'; }
    public function description(): string { return 'One agent\'s commission for a period: rent collected on their units, their team, what was paid to their lead, sales, payouts and what is due.'; }
    public function icon(): string { return 'fa-file-invoice-dollar'; }
    public function rights(): array { return ['agent_management.view']; }
    public function usesAgentFilter(): bool { return true; }

    /** Agents download their own statement without the general "download reports" right. */
    public function selfService(): bool { return true; }

    public function allows(User $user): bool
    {
        return parent::allows($user) || AgentProfileService::current($user) !== null;
    }

    /** The agents this person may pick: everyone for those who see all commission, else themselves and their team. */
    public function agentChoices(User $user)
    {
        $scope = AgentProfileService::commissionScope($user);
        $agents = Agent::where('created_by', business_owner_id())->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'company_name', 'agent_type', 'reports_to_agent_id', 'has_team']);

        return $agents->filter(fn (Agent $a) => $scope === null ? AgentProfileService::canSeeCommissionOf($a, $user) : in_array($a->id, $scope, true))->values();
    }

    public function build(ReportFilters $f, User $user): ReportResult
    {
        $result = new ReportResult();
        $choices = $this->agentChoices($user);
        $agent = ($f->agentId ? $choices->firstWhere('id', $f->agentId) : null) ?? AgentProfileService::current($user) ?? null;
        if ($agent && !$choices->contains('id', $agent->id)) {
            $agent = null;
        }
        if (!$agent) {
            return $result->note($choices->isEmpty() ? 'There are no agents to show.' : 'Choose an agent with the agent filter.');
        }
        $agent = Agent::find($agent->id);
        $s = $this->commission->statement($agent, $f->from, $f->to);
        $fig = $s['figures'];
        $cur = $s['currency'];
        $status = fn (array $l) => !empty($l['paid']) ? 'Paid out' : (($l['status'] ?? null) === 'pending' ? 'Waiting for approval' : 'Due');

        $result->metric('Commission earned', $fig['total_commission'], 'money', $agent->display_name, $cur);
        if (($fig['team_commission'] ?? 0) > 0) {
            $result->metric('Of which team', $fig['team_commission'], 'money', ($fig['team_paid_through'] ?? 0) > 0 ? money($fig['team_paid_through'], $cur) . ' to pass on to sub-agents' : 'Lead\'s part on units given to sub-agents', $cur);
        }
        if (($fig['paid_to_lead'] ?? 0) > 0) {
            $result->metric('Paid to ' . ($s['team']['lead'] ?? 'lead'), $fig['paid_to_lead'], 'money', 'Earned by ' . $agent->display_name . ', paid to their lead or agency', $cur);
        }
        $result->metric('Due now', $s['due']['total'], 'money', $s['due']['clawback'] > 0 ? money($s['due']['clawback'], $cur) . ' clawed back' : 'Earned and not paid out yet', $cur)
            ->metric('Rent collected', $fig['total_payments'], 'money', $fig['tenant_count'] . ' paying ' . \Illuminate\Support\Str::plural('tenancy', $fig['tenant_count']) . ' on ' . $agent->display_name . '\'s units', $cur);

        $line = fn (array $l) => ['date' => $l['date'], 'tenant' => $l['tenant'], 'tenancy' => $l['tenancy_ref'], 'property' => trim($l['property'] . ($l['unit'] ? ' · ' . $l['unit'] : '')),
            'invoice' => $l['invoice'], 'rent' => $l['amount'], 'rate' => $l['rate'], 'commission' => $l['commission'], 'status' => $status($l), 'currency' => $l['currency'] ?? $cur];
        $result->section('Rent collected on ' . $agent->display_name . '\'s units', [
            'date' => ['Date', 'date'], 'tenant' => ['Tenant', 'text'], 'tenancy' => ['Tenancy', 'text'], 'property' => ['Property · unit', 'text'], 'invoice' => ['Invoice', 'text'],
            'rent' => ['Rent', 'money'], 'rate' => ['Rate %', 'percent'], 'commission' => ['Commission', 'money'], 'status' => ['Status', 'text'],
        ], array_map($line, $s['lines']), true, 'Own commission: rent collected on the tenancies credited to this agent, at the rate in force when it came in.', 'No rent was collected on this agent\'s units in this period.');

        if ($s['override_lines']) {
            $team = collect($s['override_lines']);
            // Per sub-agent: rent on their units (counted once), the lead's part, and their commission paid through the lead.
            $bySub = $team->groupBy('agent')->map(function ($lines, $name) use ($cur) {
                $leadPart = $lines->where('part', 'Lead\'s part');
                $through = $lines->where('part', 'Sub-agent\'s, paid through');
                return ['sub_agent' => $name, 'payments' => ($leadPart->isNotEmpty() ? $leadPart : $through)->count(),
                    'rent' => round((float) ($leadPart->isNotEmpty() ? $leadPart : $through)->sum('amount'), 2),
                    'lead_part' => round((float) $leadPart->sum('commission'), 2), 'through' => round((float) $through->sum('commission'), 2), 'currency' => $cur];
            })->values();
            $columns = ['sub_agent' => ['Sub-agent', 'text'], 'payments' => ['Payments', 'number'], 'rent' => ['Rent collected', 'money'], 'lead_part' => ['Lead\'s part', 'money']];
            if ($bySub->sum('through') > 0) {
                $columns['through'] = ['Their commission, paid through', 'money'];
            }
            $result->section('Team by sub-agent', $columns, $bySub, true, 'Units given to sub-agents. The lead\'s part is what the lead keeps; commission paid through the lead is passed on to the sub-agent.');
            $result->section('Team payments', [
                'date' => ['Date', 'date'], 'sub_agent' => ['Sub-agent', 'text'], 'tenant' => ['Tenant', 'text'], 'property' => ['Property · unit', 'text'],
                'rent' => ['Rent', 'money'], 'part' => ['Part', 'text'], 'commission' => ['Commission', 'money'], 'status' => ['Status', 'text'],
            ], $team->map(fn ($l) => ['date' => $l['date'], 'sub_agent' => $l['agent'], 'tenant' => $l['tenant'], 'property' => trim($l['property'] . ($l['unit'] ? ' · ' . $l['unit'] : '')),
                'rent' => $l['amount'], 'part' => $l['part'], 'commission' => $l['commission'], 'status' => $status($l), 'currency' => $l['currency'] ?? $cur]), false);
        }

        if ($s['paid_to_lead_lines']) {
            $result->section('Paid to ' . ($s['team']['lead'] ?? 'lead'), [
                'date' => ['Date', 'date'], 'tenant' => ['Tenant', 'text'], 'property' => ['Property · unit', 'text'], 'rent' => ['Rent', 'money'], 'commission' => ['Commission', 'money'], 'paid_to' => ['Paid to', 'text'],
            ], array_map(fn ($l) => ['date' => $l['date'], 'tenant' => $l['tenant'], 'property' => trim($l['property'] . ($l['unit'] ? ' · ' . $l['unit'] : '')),
                'rent' => $l['amount'], 'commission' => $l['commission'], 'paid_to' => $l['paid_to'], 'currency' => $l['currency'] ?? $cur], $s['paid_to_lead_lines']), true,
                'Commission this agent earned that is paid to their lead or agency, who pays them.');
        }

        if ($s['sale_lines']) {
            $result->section('House sales', [
                'date' => ['Date', 'date'], 'sale' => ['Sale', 'text'], 'buyer' => ['Buyer', 'text'], 'property' => ['Property · house', 'text'], 'received' => ['Received', 'money'], 'commission' => ['Commission', 'money'], 'status' => ['Status', 'text'],
            ], array_map(fn ($l) => ['date' => $l['date'], 'sale' => $l['sale'], 'buyer' => $l['buyer'], 'property' => trim($l['property'] . ($l['unit'] ? ' · House ' . $l['unit'] : '')),
                'received' => $l['amount'], 'commission' => $l['commission'], 'status' => $status($l), 'currency' => $l['currency'] ?? $cur], $s['sale_lines']), true);
        }

        if ($s['period_lines']) {
            $result->section('Period commission', [
                'from' => ['From', 'date'], 'to' => ['To', 'date'], 'agreement' => ['How', 'text'], 'basis' => ['Basis', 'money'], 'commission' => ['Commission', 'money'], 'status' => ['Status', 'text'],
            ], array_map(fn ($l) => ['from' => $l['from'], 'to' => $l['to'], 'agreement' => $l['agreement'] . ($l['kind'] === 'adjustment' ? ' (adjustment)' : ''), 'basis' => $l['basis'],
                'commission' => $l['commission'], 'status' => $status($l), 'currency' => $cur], $s['period_lines']), true);
        }

        if ($s['clawbacks']) {
            $result->section('Clawbacks', ['date' => ['Paid on', 'date'], 'tenant' => ['Tenant', 'text'], 'invoice' => ['Invoice', 'text'], 'rent' => ['Rent reversed', 'money'], 'commission' => ['Clawback', 'money']],
                array_map(fn ($l) => ['date' => $l['date'], 'tenant' => $l['tenant'], 'invoice' => $l['invoice'], 'rent' => $l['amount'], 'commission' => -$l['commission'], 'currency' => $l['currency'] ?? $cur], $s['clawbacks']), true,
                'Commission already paid on payments that were later reversed. It is taken off the next payout.');
        }

        $result->section('Payouts', [
            'paid_at' => ['Paid', 'date'], 'period' => ['For', 'text'], 'method' => ['Method · reference', 'text'], 'own' => ['Own', 'money'], 'team' => ['Team', 'money'], 'clawback' => ['Clawback', 'money'], 'total' => ['Total', 'money'],
        ], $s['payouts']->map(fn ($p) => ['paid_at' => $p->paid_at?->toDateString(), 'period' => $p->period_from->format('j M') . ' – ' . $p->period_to->format('j M Y'),
            'method' => trim(str_replace('_', ' ', (string) $p->method) . ($p->reference ? ' · ' . $p->reference : '')) ?: '—',
            'own' => (float) $p->commission, 'team' => (float) $p->override, 'clawback' => -(float) $p->clawback, 'total' => (float) $p->total, 'currency' => $p->currency ?: $cur]), false, 'Every payout to this agent, any period.', 'No commission has been paid out yet.');

        if ($s['team']) {
            $result->note(($s['team']['role'] === 'lead' ? 'Team terms: ' : 'Team: ') . $s['team']['summary'] . ' ' . $s['team']['paid']);
        }
        $result->note('Commission is recorded when rent is collected, at the rates and assignments in force then; later changes never rewrite it. Commission waiting for approval is not counted as earned.');

        return $result;
    }
}
