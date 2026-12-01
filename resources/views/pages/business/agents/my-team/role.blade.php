@extends('pages.business.layouts.app')

@section('content')
@include('pages.business.tenant.partials.header', ['title' => $role ? 'Edit team role' : 'New team role'])
@php $granted = old('permissions', $role?->permissions ?? []); @endphp

<div class="content d-flex flex-column flex-column-fluid tenant-workspace my-team-page" id="kt_content">
    <div class="container-xxl" id="kt_content_container">
        <header class="tenant-page-heading">
            <div>
                <span class="tenant-eyebrow"><a href="{{ route('business.my_team') }}">My team</a> · Team role</span>
                <h1>{{ $role ? $role->name : 'New team role' }}</h1>
                <p>Tick what sub-agents with this role can see and do. Only rights you have yourself are offered, and they always see only the units you give them.</p>
            </div>
        </header>

        @include('pages.business.tenant.movement.partials.flash')

        <form method="post" action="{{ $role ? route('business.my_team.roles.update', $role->id) : route('business.my_team.roles.store') }}" novalidate>
            @csrf
            @if($role) @method('PUT') @endif
            <section class="tenant-panel tenant-panel--padded mb-5">
                <div class="agent-grid">
                    <div class="agent-span-2"><label class="form-label required" for="tr_name">Role name</label><input id="tr_name" name="name" value="{{ old('name', $role?->name) }}" class="form-control" maxlength="100" required placeholder="e.g. Leasing assistant"></div>
                    <div class="agent-span-2"><label class="form-label" for="tr_desc">Description</label><input id="tr_desc" name="description" value="{{ old('description', $role?->description) }}" class="form-control" maxlength="500"></div>
                </div>
            </section>

            @forelse($sections as $section)
                <section class="tenant-panel tenant-panel--padded mb-4">
                    <h2 class="report-section-title"><i class="fas {{ $section['icon'] }} me-1" aria-hidden="true"></i>{{ $section['label'] }}</h2>
                    @foreach($section['groups'] as $group)
                        <fieldset class="team-role-group">
                            <legend>{{ $group['label'] }}@if($group['description'])<small>{{ $group['description'] }}</small>@endif</legend>
                            <div class="agent-checks agent-checks--cards">
                                @foreach($group['actions'] as $action)
                                    <label>
                                        <input type="checkbox" name="permissions[{{ $group['group'] }}][]" value="{{ $action['key'] }}" @checked(in_array($action['key'], (array) ($granted[$group['group']] ?? []), true))>
                                        <span>{{ $action['label'] }}@if($action['help'])<small>{{ $action['help'] }}</small>@endif</span>
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                    @endforeach
                </section>
            @empty
                <section class="tenant-panel"><div class="tenant-empty"><h3>Nothing to hand out</h3><p>Your own role has no rights you can give a team. Ask the business to widen it.</p></div></section>
            @endforelse

            <div class="agent-form-actions">
                <a href="{{ route('business.my_team') }}" class="btn btn-light">Cancel</a>
                <button type="submit" class="btn btn-primary">{{ $role ? 'Save role' : 'Create role' }}</button>
            </div>
        </form>
    </div>
</div>
@endsection
