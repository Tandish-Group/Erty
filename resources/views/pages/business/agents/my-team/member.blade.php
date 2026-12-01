@extends('pages.business.layouts.app')

@section('content')
@include('pages.business.tenant.partials.header', ['title' => $member ? 'Edit sub-agent' : 'Add a sub-agent'])
@php
    $v = fn (string $field, $default = null) => old($field, $member?->{$field} ?? $default);
    $signsIn = (bool) old('signs_in', false);
    $kind = old('agent_type', 'contractor');
    $pct = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.') . '%';
    $shared = $lead->sharesWithTeam();
@endphp

<div class="content d-flex flex-column flex-column-fluid tenant-workspace my-team-page" id="kt_content">
    <div class="container-xxl" id="kt_content_container">
        <header class="tenant-page-heading">
            <div>
                <span class="tenant-eyebrow"><a href="{{ route('business.my_team') }}">My team</a> · {{ $member ? 'Edit' : 'Add' }}</span>
                <h1>{{ $member ? $member->display_name : 'Add a sub-agent' }}</h1>
                @if($shared)
                    <p>They work on the units you give them. Their commission is a share of yours on those units ({{ $pct($lead->override_rate) }} of rent collected), so you decide what they earn.</p>
                @else
                    <p>They work on the units you give them. They earn their own commission, set by the business, and you earn {{ $pct($lead->override_rate) }} of rent collected on top.</p>
                @endif
            </div>
        </header>

        @include('pages.business.tenant.movement.partials.flash')

        <form method="post" action="{{ $member ? route('business.my_team.update', $member->profile_route_token) : route('business.my_team.store') }}" class="agent-form" data-agent-form novalidate>
            @csrf
            @if($member) @method('PUT') @endif

            <section class="tenant-panel tenant-panel--padded agent-section">
                <div class="agent-step"><span class="agent-step-no">1</span><div><h2>{{ $member ? 'Contact and status' : 'Who they are' }}</h2><p>{{ $member ? 'Their name and e-mail are kept by the business; you can update their phone.' : 'Their e-mail is where the sign-in invitation goes, if you invite them.' }}</p></div></div>
                @unless($member)
                    <div class="agent-choices mb-4" role="radiogroup" aria-label="Kind">
                        @foreach(['contractor' => 'Works with you on commission.', 'employee' => 'On the payroll.'] as $key => $about)
                            <label class="transfer-unit"><input type="radio" name="agent_type" value="{{ $key }}" @checked($kind === $key)>
                                <span><strong>{{ \App\Models\Agent::KINDS[$key] }}</strong><small>{{ $about }}</small></span></label>
                        @endforeach
                    </div>
                @endunless
                <div class="agent-grid">
                    @unless($member)
                        <div><label class="form-label required" for="mt_first">First name</label><input id="mt_first" name="first_name" value="{{ old('first_name') }}" class="form-control" maxlength="100" required autocomplete="off"></div>
                        <div><label class="form-label required" for="mt_last">Last name</label><input id="mt_last" name="last_name" value="{{ old('last_name') }}" class="form-control" maxlength="100" required autocomplete="off"></div>
                        <div><label class="form-label required" for="mt_email">E-mail</label><input id="mt_email" type="email" name="email" value="{{ old('email') }}" class="form-control" maxlength="150" required autocomplete="off"></div>
                    @endunless
                    <div><label class="form-label required" for="mt_phone">Phone</label><input id="mt_phone" type="tel" name="phone" value="{{ $v('phone') !== '-' ? $v('phone') : '' }}" class="form-control" maxlength="20" required></div>
                    @if($member)
                        <div><label class="form-label" for="mt_active">Status</label>
                            <select id="mt_active" name="active" class="form-select">
                                <option value="1" @selected((bool) old('active', $member->is_active))>Active</option>
                                <option value="0" @selected(!(bool) old('active', $member->is_active))>Switched off (left the team)</option>
                            </select><small class="form-text">Switching off stops their sign-in and hands their units back to you.</small></div>
                    @endif
                </div>
            </section>

            <section class="tenant-panel tenant-panel--padded agent-section">
                <div class="agent-step"><span class="agent-step-no">2</span><div><h2>What they earn</h2>
                    <p>@if($shared)A share of your {{ $pct($lead->override_rate) }} on the units you give them.@else Their own commission, set by the business. You earn {{ $pct($lead->override_rate) }} on top.@endif</p></div></div>
                @if($shared)
                    <div class="agent-grid">
                        <div><label class="form-label required" for="mt_split">Their share (%)</label>
                            <input id="mt_split" type="number" min="0" max="100" step="0.01" name="split" value="{{ old('split', $split) }}" class="form-control" required data-split data-rate="{{ (float) $lead->override_rate }}">
                            <small class="form-text">@if($member)A change applies to rent collected from today.@else Your default is {{ $pct($lead->team_split_pct) }}.@endif</small></div>
                        <div><span class="form-label">That is</span><p class="my-team-earns" data-split-result>{{ $pct((float) $lead->override_rate * (float) old('split', $split) / 100) }} of rent collected</p></div>
                    </div>
                @else
                    <p class="text-muted fs-7 mb-0">Ask the business if their commission needs to change.</p>
                @endif
            </section>

            <section class="tenant-panel tenant-panel--padded agent-section">
                <div class="agent-step"><span class="agent-step-no">3</span><div><h2>Signing in</h2><p>They see only what their team role allows, and only on the units you give them.</p></div></div>
                @if($login)
                    <div class="agent-grid">
                        <div class="agent-span-2"><label class="form-label required" for="mt_role">Team role</label>
                            <select id="mt_role" name="business_role_id" class="form-select">
                                @foreach($roles as $role)<option value="{{ $role->id }}" @selected((int) old('business_role_id', $login->business_role_id) === $role->id)>{{ $role->name }}</option>@endforeach
                            </select>
                            <small class="form-text">They sign in as {{ $login->email }}.</small></div>
                    </div>
                @else
                    <input type="hidden" name="signs_in" value="0">
                    <label class="transfer-unit agent-toggle"><input type="checkbox" name="signs_in" value="1" @checked($signsIn) data-signs-in @disabled($roles->isEmpty())>
                        <span><strong>Invite them to sign in</strong><small>They get an e-mail with a link to set their password.</small></span></label>
                    @if($roles->isEmpty())<small class="form-text d-block mt-2">Create a <a href="{{ route('business.my_team.roles.create') }}">team role</a> first to invite people to sign in.</small>@endif
                    <div class="agent-grid mt-4" data-role-field @unless($signsIn) hidden @endunless>
                        <div class="agent-span-2"><label class="form-label required" for="mt_role">Team role</label>
                            <select id="mt_role" name="business_role_id" class="form-select">
                                @foreach($roles as $role)<option value="{{ $role->id }}" @selected((int) old('business_role_id') === $role->id)>{{ $role->name }}</option>@endforeach
                            </select></div>
                    </div>
                @endif
            </section>

            <section class="tenant-panel tenant-panel--padded agent-section">
                <div class="agent-step"><span class="agent-step-no">4</span><div><h2>Notes</h2><p>Optional.</p></div></div>
                <textarea id="mt_notes" name="notes" rows="3" maxlength="2000" class="form-control" aria-label="Notes">{{ $v('notes') }}</textarea>
            </section>

            <div class="agent-form-actions">
                <a href="{{ route('business.my_team') }}" class="btn btn-light">Cancel</a>
                <button type="submit" class="btn btn-primary">{{ $member ? 'Save' : 'Add to my team' }}</button>
            </div>
        </form>
    </div>
</div>
<script>
    document.addEventListener('change', function (event) {
        if (event.target.matches('[data-signs-in]')) document.querySelector('[data-role-field]').hidden = !event.target.checked;
    });
    document.addEventListener('input', function (event) {
        if (!event.target.matches('[data-split]')) return;
        const pct = Math.max(0, Math.min(100, parseFloat(event.target.value) || 0));
        const earns = Math.round(parseFloat(event.target.dataset.rate) * pct) / 100;
        document.querySelector('[data-split-result]').textContent = earns + '% of rent collected';
    });
</script>
@endsection
