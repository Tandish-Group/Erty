@extends('pages.business.layouts.app')

@section('content')
@include('pages.business.tenant.partials.header', ['title' => 'My team'])
@php
    use App\Models\Agent;
    use App\Services\Agents\AgentTeams;
    $pct = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.') . '%';
@endphp

<div class="content d-flex flex-column flex-column-fluid tenant-workspace my-team-page" id="kt_content">
    <div class="container-xxl" id="kt_content_container">
        <header class="tenant-page-heading">
            <div>
                <span class="tenant-eyebrow"><a href="{{ route('business.my_agent') }}">My agent dashboard</a> · My team</span>
                <h1>{{ $lead->display_name }}'s team</h1>
                <p>Add your sub-agents, decide what each can see with your team roles, and set their share of your commission. They work on the units you give them on your properties.</p>
            </div>
            <div class="tenant-heading-actions"><a href="{{ route('business.my_team.create') }}" class="btn btn-primary"><i class="fas fa-user-plus me-1" aria-hidden="true"></i>Add a sub-agent</a></div>
        </header>

        @include('pages.business.tenant.movement.partials.flash')

        <div class="tenant-metrics report-metrics mb-6" style="--report-cols: 3">
            <div><span>Sub-agents</span><strong>{{ $members->where('is_active', true)->count() }}</strong><small>{{ $members->where('is_active', true)->whereNotNull('user_id')->count() }} sign in</small></div>
            <div><span>Your commission on their units</span><strong>{{ $pct($lead->override_rate) }}</strong><small>of rent collected, {{ $lead->sharesWithTeam() ? 'shared with them' : 'on top of what they earn' }}</small></div>
            <div><span>Who is paid</span><strong class="my-team-paid">{{ $paysTo === 'lead' ? 'You' : 'Each sub-agent' }}</strong><small>{{ $paysTo === 'lead' ? 'You pay your people yourself' : 'Their commission is paid to them' }} · set by the business</small></div>
        </div>

        <section class="tenant-panel tenant-panel--padded mb-6" aria-labelledby="mt-members">
            <h2 id="mt-members" class="report-section-title">Sub-agents</h2>
            @if($members->isEmpty())
                <div class="tenant-empty"><i class="fas fa-users" aria-hidden="true"></i><h3>No sub-agents yet</h3>
                    <p>Add the people who work with you. Create a team role first if they will sign in, so you decide what they can see and do.</p>
                    <a href="{{ route('business.my_team.create') }}" class="btn btn-primary">Add a sub-agent</a></div>
            @else
                <div class="tenant-table-scroll" role="region" aria-label="Sub-agents" tabindex="0">
                    <table class="tenant-table">
                        <thead><tr><th>Sub-agent</th><th>Sign-in</th><th class="text-end">Their share</th><th class="text-end">Units</th><th>Status</th><th class="text-end"><span class="visually-hidden">Edit</span></th></tr></thead>
                        <tbody>
                        @foreach($members as $member)
                            @php $login = $member->user_id ? ($logins[$member->user_id] ?? null) : null; $unitCount = ($units['residential'][$member->id] ?? 0) + ($units['commercial'][$member->id] ?? 0); @endphp
                            <tr>
                                <td>{{ $member->display_name }}<small class="d-block text-muted">{{ Agent::KINDS[$member->agent_type] ?? 'Agent' }} · {{ $member->email }}</small></td>
                                <td>@if($login){{ $login->businessRole?->name ?? 'Signs in' }}@php $seen = $login->last_login_at ?? $login->invitation_accepted_at; @endphp<small class="d-block text-muted">{{ $login->is_suspended ? 'Sign-in stopped' : ($seen ? 'Last signed in ' . \Carbon\Carbon::parse($seen)->diffForHumans() : 'Invited, not signed in yet') }}</small>@else<span class="text-muted">No sign-in</span>@endif</td>
                                <td class="text-end">@if($lead->sharesWithTeam()){{ $pct($splits[$member->id] ?? $lead->team_split_pct) }}<small class="d-block text-muted">= {{ $pct((float) $lead->override_rate * ($splits[$member->id] ?? $lead->team_split_pct) / 100) }} of rent</small>@else<span class="text-muted">Own commission</span><small class="d-block text-muted">set by the business</small>@endif</td>
                                <td class="text-end">{{ $unitCount }}</td>
                                <td><span class="badge badge-light-{{ $member->is_active ? 'success' : 'secondary' }}">{{ $member->is_active ? 'Active' : 'Switched off' }}</span></td>
                                <td class="text-end"><a href="{{ route('business.my_team.edit', $member->profile_route_token) }}" class="btn btn-sm btn-light">Edit</a></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="report-section-desc mt-3 mb-0">Give a sub-agent units from the unit list of one of your properties (Assign agent). They see only those units.</p>
            @endif
        </section>

        <section class="tenant-panel tenant-panel--padded" aria-labelledby="mt-roles">
            <div class="crm-panel-head">
                <div><h2 id="mt-roles" class="report-section-title">Team roles</h2><p>What a sub-agent who signs in can see and do. Built from rights you have yourself, always limited to the units you give them. The business can see and change these roles.</p></div>
                <a href="{{ route('business.my_team.roles.create') }}" class="btn btn-sm btn-light"><i class="fas fa-plus me-1" aria-hidden="true"></i>New team role</a>
            </div>
            @forelse($roles as $role)
                <div class="crm-row">
                    <div class="crm-row-main"><span class="crm-row-title">{{ $role->name }}</span><small>{{ $role->description ?: collect($role->permissions)->keys()->map(fn ($g) => str_replace('_', ' ', $g))->implode(', ') }}</small></div>
                    <span class="text-muted small me-3">{{ $role->assigned_users_count }} {{ \Illuminate\Support\Str::plural('person', $role->assigned_users_count) }}</span>
                    <a href="{{ route('business.my_team.roles.edit', $role->id) }}" class="btn btn-sm btn-light">Edit</a>
                </div>
            @empty
                <p class="text-muted mb-0">No team roles yet. Create one before inviting sub-agents to sign in.</p>
            @endforelse
        </section>
    </div>
</div>
@endsection
