{{-- Team: a lead's (or agency's) sub-agents, their shares and who is paid; or the lead a sub-agent works under.
     Changed on the agent form (Edit); a lead manages their own sub-agents from My team. --}}
@php $pct = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.') . '%'; @endphp
<div class="card border-0 shadow-sm mb-6">
    <div class="card-header border-0 pt-6 d-flex justify-content-between align-items-center">
        <h2 class="card-title fs-4 fw-bold">Team</h2>
        @if($canEdit)<a href="{{ route('agent_management.edit', $agent->profile_route_token) }}" class="btn btn-sm btn-light">Edit</a>@endif
    </div>
    <div class="card-body pt-2 fs-7">
        @if($agent->has_team)
            <dl class="agent-team-facts">
                @if($agent->sharesWithTeam())
                    <dt>Commission on their team's units</dt><dd>{{ $pct($agent->override_rate) }} of rent collected, shared with the sub-agent</dd>
                    <dt>Sub-agents' share by default</dt><dd>{{ $pct($agent->team_split_pct) }} of that</dd>
                @else
                    <dt>Commission on their team's units</dt><dd>{{ $pct($agent->override_rate) }} of rent collected, on top of what each sub-agent earns</dd>
                @endif
                <dt>Who is paid for the team's work</dt><dd>{{ \App\Services\Agents\AgentTeams::PAYS_TO[$team['pays_to']] }}</dd>
            </dl>
            <h3 class="fs-7 fw-bold mt-4 mb-2">Sub-agents ({{ $agent->subAgents->count() }})</h3>
            @forelse($agent->subAgents as $sub)
                <div class="d-flex justify-content-between gap-2 mb-1">
                    <span><a href="{{ route('agent_management.profile', $sub->profile_route_token) }}">{{ $sub->display_name }}</a>@if(!$sub->user_id)<span class="text-muted"> · no sign-in</span>@endif</span>
                    <span class="text-muted">{{ $agent->sharesWithTeam() ? $pct($team['splits'][$sub->id] ?? $agent->team_split_pct) . ' share' : 'own commission' }}</span>
                </div>
            @empty
                <p class="text-muted mb-0">No sub-agents yet. Once {{ $agent->display_name }} signs in, they add their own under My team.</p>
            @endforelse
        @elseif($agent->reportsTo)
            <p class="mb-1">Sub-agent of <a href="{{ route('agent_management.profile', $agent->reportsTo->profile_route_token) }}">{{ $agent->reportsTo->display_name }}</a>.</p>
            <p class="text-muted mb-0">
                @if($agent->reportsTo->sharesWithTeam())
                    On units their lead gives them they earn {{ $pct($team['split'] ?? $agent->reportsTo->team_split_pct) }} of the lead's commission{{ $team['pays_to'] === 'lead' ? ', paid to ' . $agent->reportsTo->display_name . ', who pays them' : '' }}.
                @else
                    They earn their own commission, and their lead earns {{ $pct($agent->reportsTo->override_rate) }} on top{{ $team['pays_to'] === 'lead' ? '; theirs is paid to ' . $agent->reportsTo->display_name . ', who pays them' : '' }}.
                @endif
            </p>
        @else
            <p class="text-muted mb-0">Works directly for the business, with no sub-agents.@if($canEdit) Mark them as having sub-agents, or place them in a lead's team, with Edit.@endif</p>
        @endif
    </div>
</div>
