@extends('pages.business.layouts.app')

@section('content')
@include('pages.business.tenant.partials.header', ['title' => 'Leads'])
@php
    use App\Enums\LeadWorkflowPhaseEnum;
    use App\Http\Controllers\Business\Crm\LeadManagementController as Leads;
    use App\Services\Crm\LeadPipeline;
    $tab = fn (string $view) => route('lead_management.index', array_filter(array_merge(request()->except('page', 'view'), ['view' => $view === 'open' ? null : $view])));
    $narrowed = $filters['q'] !== '' || $filters['phase'] || $filters['priority'] || $filters['agent'] || $filters['property'] || $filters['source'];
    $agentName = fn ($a) => $a ? (trim($a->first_name . ' ' . $a->last_name) ?: $a->company_name) : null;
    $purposes = ['rent' => 'Rent', 'buy' => 'Buy', 'lease' => 'Lease'];
    $timelines = ['immediately' => 'now', 'within_1_month' => 'within a month', '1_3_months' => 'in 1–3 months', '3_6_months' => 'in 3–6 months', '6_months_plus' => 'in 6+ months', 'flexible' => 'flexible'];
    $canCreate = can_open('/customer_relationship/lead_management/onboarding/lead');
    $stale = now()->subDays($staleDays);
@endphp

<div class="content d-flex flex-column flex-column-fluid tenant-workspace crm-home leads-page" id="kt_content">
    <div class="container-xxl" id="kt_content_container">
        <header class="tenant-page-heading">
            <div>
                <span class="tenant-eyebrow">@if(can_open('/customer_relationship'))<a href="/customer_relationship">CRM</a>@else CRM @endif · Leads</span>
                <h1>Leads</h1>
                <p>Everyone who has asked about renting or buying, what they are looking for, and who is following them up. A lead becomes a tenant or a buyer when it is converted.</p>
            </div>
            <div class="tenant-heading-actions">
                @if($canCreate)<a href="/customer_relationship/lead_management/onboarding/lead" class="btn btn-primary"><i class="fas fa-plus me-1" aria-hidden="true"></i>Capture a lead</a>@endif
            </div>
        </header>

        <nav class="docs-tabs mb-5" aria-label="Lead views">
            @foreach(Leads::VIEWS as $key => $label)
                <a href="{{ $tab($key) }}" class="docs-tab {{ $filters['view'] === $key ? 'is-active' : '' }}" @if($filters['view'] === $key) aria-current="page" @endif
                   @if($key === 'attention') title="Open leads not contacted for {{ $staleDays }} days, or past their follow-up date" @endif>
                    @if($key === 'attention')<i class="fas fa-exclamation-circle" aria-hidden="true"></i>@endif<span>{{ $label }}</span><em>{{ $counts[$key] }}</em>
                </a>
            @endforeach
        </nav>

        <form method="get" class="tenant-panel tenant-panel--padded report-filters mb-6" role="search">
            @if($filters['view'] !== 'open')<input type="hidden" name="view" value="{{ $filters['view'] }}">@endif
            <div class="docs-search"><label for="ld_q" class="form-label">Search</label>
                <input id="ld_q" type="search" name="q" value="{{ $filters['q'] }}" class="form-control form-control-sm" placeholder="Name, company, e-mail, phone or area"></div>
            <div><label for="ld_phase" class="form-label">Phase</label>
                <select id="ld_phase" name="phase" class="form-select form-select-sm">
                    <option value="">Any phase</option>
                    @foreach(LeadWorkflowPhaseEnum::cases() as $phase)<option value="{{ $phase->value }}" @selected($filters['phase'] === $phase->value)>{{ $phase->label() }}</option>@endforeach
                </select></div>
            <div><label for="ld_priority" class="form-label">Priority</label>
                <select id="ld_priority" name="priority" class="form-select form-select-sm">
                    <option value="">Any priority</option>
                    @foreach(LeadPipeline::PRIORITIES as $key => $label)<option value="{{ $key }}" @selected($filters['priority'] === $key)>{{ $label }}</option>@endforeach
                </select></div>
            <div><label for="ld_agent" class="form-label">Agent</label>
                <select id="ld_agent" name="agent" class="form-select form-select-sm">
                    <option value="">Any agent</option>
                    @foreach($agents as $agent)<option value="{{ $agent->id }}" @selected($filters['agent'] === $agent->id)>{{ $agentName($agent) }}</option>@endforeach
                </select></div>
            <div><label for="ld_property" class="form-label">Property</label>
                <select id="ld_property" name="property" class="form-select form-select-sm">
                    <option value="">Any property</option>
                    @foreach($properties as $id => $title)<option value="{{ $id }}" @selected($filters['property'] === (int) $id)>{{ $title }}</option>@endforeach
                </select></div>
            @if($sources->count() > 1)
                <div><label for="ld_source" class="form-label">Source</label>
                    <select id="ld_source" name="source" class="form-select form-select-sm">
                        <option value="">Any source</option>
                        @foreach($sources as $source)<option value="{{ $source }}" @selected($filters['source'] === $source)>{{ ucwords(str_replace('_', ' ', $source)) }}</option>@endforeach
                    </select></div>
            @endif
            <div><label for="ld_sort" class="form-label">Order</label>
                <select id="ld_sort" name="sort" class="form-select form-select-sm">
                    @foreach($sorts as $key => $label)<option value="{{ $key }}" @selected($filters['sort'] === $key)>{{ $label }}</option>@endforeach
                </select></div>
            <div class="report-filter-actions"><button class="btn btn-sm btn-primary">Show</button>@if($narrowed || $filters['sort'] !== 'newest')<a href="{{ route('lead_management.index', array_filter(['view' => $filters['view'] === 'open' ? null : $filters['view']])) }}" class="btn btn-sm btn-light">Reset</a>@endif</div>
        </form>

        <section class="tenant-panel tenant-panel--padded">
            @if($leads->isEmpty())
                <div class="tenant-empty"><i class="fas fa-user-plus" aria-hidden="true"></i>
                    @if($narrowed)
                        <h3>No leads match</h3><p>Try another search or filter.</p>
                    @elseif($filters['view'] === 'attention')
                        <h3>Nothing needs attention</h3><p>Every open lead has been contacted in the last {{ $staleDays }} days and no follow-up date has passed.</p>
                    @elseif($filters['view'] === 'open' && $counts['all'] === 0)
                        <h3>No leads yet</h3><p>Capture a lead when someone asks about a property: Erty sets up the follow-up tasks for their agent and tracks them until they become a tenant or buyer.</p>
                        @if($canCreate)<a href="/customer_relationship/lead_management/onboarding/lead" class="btn btn-primary">Capture a lead</a>@endif
                    @else
                        <h3>No {{ strtolower(Leads::VIEWS[$filters['view']]) }} leads</h3><p>Choose another view above.</p>
                    @endif
                </div>
            @else
                <div class="tenant-table-scroll" role="region" aria-label="Leads" tabindex="0">
                    <table class="tenant-table leads-table">
                        <thead><tr><th>Lead</th><th>Looking for</th><th>Stage</th><th class="d-none d-md-table-cell">Agent</th><th>Follow-up</th><th class="d-none d-lg-table-cell">Added</th><th class="text-end"><span class="visually-hidden">Open</span></th></tr></thead>
                        <tbody>
                        @foreach($leads as $lead)
                            @php
                                $profile = $lead->profile;
                                $url = lead_profile_url($lead);
                                $converted = $lead->converted_tenant_id || $lead->converted_sale_id;
                                $open = !$converted && !in_array($lead->status, LeadPipeline::CLOSED_STATUSES, true);
                                $followUp = $lead->follow_up_date ? \Carbon\Carbon::parse($lead->follow_up_date) : null;
                                $contacted = $lead->last_contacted_at ? \Carbon\Carbon::parse($lead->last_contacted_at) : null;
                                $late = $open && (($followUp && $followUp->lt(today())) || ($contacted ? $contacted->lt($stale) : $lead->created_at->lt($stale)));
                                $want = array_filter([$purposes[$lead->purpose] ?? null, $lead->bedrooms ? $lead->bedrooms . ' bed' : null, $lead->property_type, $lead->location_preference ? 'in ' . $lead->location_preference : null]);
                            @endphp
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-3">
                                        <span class="crm-avatar crm-avatar--{{ $lead->priority ?: 'none' }}" aria-hidden="true">{{ mb_strtoupper(mb_substr($lead->full_name, 0, 1)) }}</span>
                                        <div class="min-w-0">
                                            @if($url)<a href="{{ $url }}" class="crm-row-title">{{ $lead->full_name }}</a>@else<span class="crm-row-title">{{ $lead->full_name }}</span>@endif
                                            <small class="d-block text-muted">{{ $profile?->lead_type === 'Business' ? 'Business' : 'Individual' }}@if($profile?->email ?? $profile?->business_email) · {{ $profile->email ?? $profile->business_email }}@endif @if($profile?->phone ?? $profile?->business_phone) · {{ $profile->phone ?? $profile->business_phone }}@endif</small>
                                        </div>
                                    </div>
                                </td>
                                <td>{{ $want ? implode(' · ', $want) : '—' }}
                                    <small class="d-block text-muted">@if($lead->budget_max){{ $lead->budget_min ? money($lead->budget_min, null, 0) . ' – ' : 'Up to ' }}{{ money($lead->budget_max, null, 0) }}@endif @if($lead->timeline) · {{ $timelines[$lead->timeline] ?? str_replace('_', ' ', $lead->timeline) }}@endif @if($lead->complex) · {{ $lead->complex->title }}@endif</small></td>
                                <td>
                                    @if($converted)
                                        <span class="badge badge-light-success">Converted</span><small class="d-block text-muted">{{ $lead->converted_sale_id ? 'Buyer' : 'Tenant' }}@if($lead->converted_at) · {{ \Carbon\Carbon::parse($lead->converted_at)->format('j M Y') }}@endif</small>
                                    @elseif($lead->status === 'closed_lost')
                                        <span class="badge badge-light-secondary">Lost</span>
                                    @else
                                        {{ LeadWorkflowPhaseEnum::tryFrom((string) $lead->workflow_phase)?->label() ?? 'Qualification & Matching' }}
                                        <small class="d-block text-muted">{{ Leads::STATUSES[$lead->status] ?? ucfirst((string) $lead->status) }}@if($lead->readyToConvert()) · <span class="text-success">ready to convert</span>@endif</small>
                                    @endif
                                    <span class="crm-chip crm-chip--{{ $lead->priority ?: 'none' }} mt-1">{{ LeadPipeline::priorityLabel($lead->priority) }}</span>
                                </td>
                                <td class="d-none d-md-table-cell">{!! $lead->assignedAgent ? profile_link(agent_profile_url($lead->assignedAgent), $agentName($lead->assignedAgent)) : '<span class="text-muted">No agent</span>' !!}</td>
                                <td class="text-nowrap">
                                    @if(!$open)
                                        <span class="text-muted">—</span>
                                    @else
                                        @if($followUp)<span class="{{ $followUp->lt(today()) ? 'text-danger fw-semibold' : '' }}">Due {{ $followUp->format('j M') }}</span>@else<span class="text-muted">No date set</span>@endif
                                        <small class="d-block {{ $late ? 'text-danger' : 'text-muted' }}">{{ $contacted ? 'Contacted ' . $contacted->diffForHumans() : 'Never contacted' }}</small>
                                    @endif
                                </td>
                                <td class="d-none d-lg-table-cell text-nowrap">{{ $lead->created_at->format('j M Y') }}<small class="d-block text-muted">{{ ucwords(str_replace('_', ' ', $lead->source ?: 'no source')) }}@if($lead->creator) · {{ trim($lead->creator->first_name . ' ' . $lead->creator->last_name) }}@endif</small></td>
                                <td class="text-end">@if($url)<a href="{{ $url }}" class="btn btn-sm btn-light">Open</a>@endif</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-5">{{ $leads->links() }}</div>
            @endif
        </section>
    </div>
</div>
@endsection
