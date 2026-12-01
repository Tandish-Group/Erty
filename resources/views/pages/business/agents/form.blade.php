@extends('pages.business.layouts.app')

@section('content')
@include('pages.business.tenant.partials.header', ['title' => $agent ? 'Edit agent' : 'Add an agent'])
@php
    use App\Models\Agent;
    use App\Services\Agents\AgentSetup;
    use App\Services\Agents\AgentTeams;
    $v = fn (string $field, $default = null) => old($field, $agent?->{$field} ?? $default);
    $kind = old('agent_type', $agent->agent_type ?? 'employee');
    $hasTeam = (bool) old('has_team', $agent->has_team ?? false);
    $teamModel = old('team_model', $agent && $agent->has_team ? ($agent->team_model ?? 'shared') : 'shared');
    $date = fn ($value) => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
    $listed = fn (string $field) => (array) old($field, $agent?->{$field} ?? []);
    $action = $agent ? route('agent_management.update', $agent->profile_route_token) : route('agent_management.store');
    $back = $agent ? route('agent_management.profile', $agent->profile_route_token) : '/agents';
    $kinds = [
        'employee' => 'One of your staff, paid a salary and/or commission.',
        'contractor' => 'Works for you on commission or a contract, not on your payroll.',
        'agency' => 'A company that finds tenants or buyers for you, with its own people.',
    ];
@endphp

<div class="content d-flex flex-column flex-column-fluid tenant-workspace agent-form-page" id="kt_content">
    <div class="container-xxl" id="kt_content_container">
        <header class="tenant-page-heading">
            <div>
                <span class="tenant-eyebrow"><a href="/agents">Agents</a> · {{ $agent ? 'Edit' : 'Add' }}</span>
                <h1>{{ $agent ? 'Edit ' . $agent->display_name : 'Add an agent or agency' }}</h1>
                <p>{{ $agent ? 'Commission changes apply to rent collected from today; commission already recorded stays as it was.' : 'Add them here, then invite them to sign in from their profile when they need to. Someone you already invite under Team & roles can be made an agent there.' }}</p>
            </div>
        </header>

        @if($errors->any())
            <div class="alert alert-danger" role="alert"><strong>Please check the form:</strong>
                <ul class="mb-0 mt-1">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
        @endif

        <form method="post" action="{{ $action }}" enctype="multipart/form-data" class="agent-form" data-agent-form novalidate>
            @csrf
            @if($agent) @method('PUT') @endif

            {{-- 1. Kind --}}
            <section class="tenant-panel tenant-panel--padded agent-section">
                <div class="agent-step"><span class="agent-step-no">1</span><div><h2>Kind</h2><p>Decides which details are asked for below.</p></div></div>
                <div class="agent-choices agent-choices--3" role="radiogroup" aria-label="Kind of agent">
                    @foreach($kinds as $key => $about)
                        <label class="transfer-unit"><input type="radio" name="agent_type" value="{{ $key }}" @checked($kind === $key) required>
                            <span><strong>{{ Agent::KINDS[$key] }}</strong><small>{{ $about }}</small></span></label>
                    @endforeach
                </div>
            </section>

            {{-- 2. Details --}}
            <section class="tenant-panel tenant-panel--padded agent-section">
                <div class="agent-step"><span class="agent-step-no">2</span><div><h2>Details</h2><p><span data-show-for="employee contractor">How to reach them. Their e-mail is also where a sign-in invitation goes.</span><span data-show-for="agency">The company, and the person you deal with there.</span></p></div></div>
                <div class="agent-grid" data-show-for="employee contractor">
                    <div><label class="form-label required" for="af_first">First name</label><input id="af_first" name="first_name" value="{{ $kind !== 'agency' ? $v('first_name') : old('first_name') }}" class="form-control" maxlength="100" autocomplete="given-name"></div>
                    <div><label class="form-label required" for="af_last">Last name</label><input id="af_last" name="last_name" value="{{ $v('last_name') }}" class="form-control" maxlength="100" autocomplete="family-name"></div>
                    <div><label class="form-label required" for="af_email">E-mail</label><input id="af_email" type="email" name="email" value="{{ $v('email') }}" class="form-control" maxlength="150" autocomplete="email"></div>
                    <div><label class="form-label required" for="af_phone">Phone</label><input id="af_phone" type="tel" name="phone" value="{{ $v('phone') !== '-' ? $v('phone') : '' }}" class="form-control" maxlength="20" autocomplete="tel"></div>
                </div>
                <div class="agent-grid" data-show-for="agency">
                    <div class="agent-span-2"><label class="form-label required" for="af_company">Company name</label><input id="af_company" name="company_name" value="{{ $v('company_name') }}" class="form-control" maxlength="150"></div>
                    <div><label class="form-label" for="af_licence">Licence number</label><input id="af_licence" name="agency_license" value="{{ $v('agency_license') }}" class="form-control" maxlength="100"></div>
                    <div><label class="form-label" for="af_reg">Registration number</label><input id="af_reg" name="business_registration_number" value="{{ $v('business_registration_number') }}" class="form-control" maxlength="100"></div>
                    <div><label class="form-label required" for="af_contact">Contact person</label><input id="af_contact" name="contact_person_name" value="{{ $v('contact_person_name') }}" class="form-control" maxlength="150"></div>
                    <div><label class="form-label required" for="af_cemail">Contact e-mail</label><input id="af_cemail" type="email" name="contact_person_email" value="{{ $v('contact_person_email') }}" class="form-control" maxlength="150"></div>
                    <div><label class="form-label required" for="af_cphone">Contact phone</label><input id="af_cphone" type="tel" name="contact_person_phone" value="{{ $v('contact_person_phone') }}" class="form-control" maxlength="20"></div>
                    <div><label class="form-label" for="af_tax">Tax PIN</label><input id="af_tax" name="tax_id" value="{{ $v('tax_id') }}" class="form-control" maxlength="100"></div>
                    <div class="agent-span-all"><label class="form-label" for="af_caddr">Company address</label><input id="af_caddr" name="company_address" value="{{ $v('company_address') }}" class="form-control" maxlength="500"></div>
                </div>
            </section>

            {{-- 3. Team --}}
            <section class="tenant-panel tenant-panel--padded agent-section">
                <div class="agent-step"><span class="agent-step-no">3</span><div><h2>Team</h2><p>Whether they lead their own sub-agents, or work in someone else's team.</p></div></div>
                <input type="hidden" name="has_team" value="0">
                <label class="transfer-unit agent-toggle"><input type="checkbox" name="has_team" value="1" @checked($hasTeam) data-has-team>
                    <span><strong>Has sub-agents</strong><small>When they sign in they add their own sub-agents, decide what each can see through their own team roles, and (with a shared rate) set each one's share.</small></span></label>

                <div class="agent-team" data-team-only @unless($hasTeam) hidden @endunless>
                    <h3 class="agent-sub">Commission on their team's units</h3>
                    <div class="agent-choices">
                        @foreach(Agent::TEAM_MODELS as $key => $label)
                            <label class="transfer-unit"><input type="radio" name="team_model" value="{{ $key }}" @checked($teamModel === $key)>
                                <span><strong>{{ $label }}</strong><small>{{ $key === 'shared' ? 'One rate per unit. The lead decides each sub-agent\'s share of it; the company never pays more than the rate.' : 'Each sub-agent earns their own commission, set by the business, and the lead earns their rate as well.' }}</small></span></label>
                        @endforeach
                    </div>
                    <div class="agent-grid mt-4">
                        <div><label class="form-label required" for="af_override">Team rate (% of rent)</label>
                            <input id="af_override" type="number" step="0.01" min="0" max="100" name="override_rate" value="{{ $v('override_rate', 0) }}" class="form-control">
                            <small class="form-text">Of rent collected on units the lead gives their team.</small></div>
                        <div data-shared-only><label class="form-label required" for="af_split">Default sub-agent share (%)</label>
                            <input id="af_split" type="number" step="0.01" min="0" max="100" name="team_split_pct" value="{{ $v('team_split_pct', 50) }}" class="form-control">
                            <small class="form-text">Of the team rate. The lead can change it per person.</small></div>
                    </div>

                    <h3 class="agent-sub">Who is paid for the team's work</h3>
                    <div class="agent-choices">
                        @foreach(AgentTeams::PAYS_TO as $key => $label)
                            <label class="transfer-unit"><input type="radio" name="team_pays_to" value="{{ $key }}" @checked(old('team_pays_to', $paysTo) === $key)>
                                <span><strong>{{ $label }}</strong><small>{{ $key === 'agents' ? 'Each sub-agent is paid their own commission in Erty.' : 'Erty pays the whole commission to the agency or lead, which pays its people itself. Each entry still shows who did the work.' }}</small></span></label>
                        @endforeach
                    </div>
                    @if($agent)<small class="form-text d-block mt-2">A change here applies to rent collected from today.</small>@endif
                </div>

                <div class="agent-grid mt-4" data-not-team @if($hasTeam) hidden @endif>
                    <div class="agent-span-2"><label class="form-label" for="af_lead">Sub-agent of</label>
                        <select id="af_lead" name="reports_to_agent_id" class="form-select">
                            <option value="">No one — works directly for the business</option>
                            @foreach($leads as $lead)@continue($agent && $lead->id === $agent->id)<option value="{{ $lead->id }}" @selected((int) $v('reports_to_agent_id') === $lead->id)>{{ $lead->display_name }} ({{ Agent::KINDS[$lead->agent_type] ?? 'Agent' }})</option>@endforeach
                        </select>
                        <small class="form-text">Only agents and agencies marked as having sub-agents are listed.</small></div>
                </div>
            </section>

            {{-- 4. Own commission --}}
            <section class="tenant-panel tenant-panel--padded agent-section">
                <div class="agent-step"><span class="agent-step-no">4</span><div><h2>Their own commission</h2><p>What they earn on tenancies and sales they hold themselves. On a shared-rate lead's units, a sub-agent is paid their share of the lead's rate instead.</p></div></div>
                <div class="agent-grid">
                    <div><label class="form-label" for="af_ctype">How they earn</label>
                        <select id="af_ctype" name="commission_type" class="form-select">
                            <option value="">No commission</option>
                            @foreach(AgentSetup::COMMISSION_TYPES as $key => $label)<option value="{{ $key }}" @selected($v('commission_type') === $key)>{{ $label }}</option>@endforeach
                        </select></div>
                    <div><label class="form-label" for="af_crate">Rate (% or amount)</label><input id="af_crate" type="number" step="0.01" min="0" name="commission_rate" value="{{ $v('commission_rate') }}" class="form-control"></div>
                </div>
            </section>

            {{-- 5. Employment & HR --}}
            <details class="tenant-panel tenant-panel--padded agent-section agent-hr" @if($errors->hasAny(['gender', 'date_of_birth', 'national_id', 'base_salary', 'bank_account', 'contract_end_date', 'linkedin_profile', 'resume', 'profile_photo'])) open @endif>
                <summary class="agent-step"><span class="agent-step-no">5</span><div><h2>Employment &amp; HR details <small>optional</small></h2><p>Personal, pay and background details for your records. Click to open.</p></div></summary>

                <div data-show-for="employee contractor">
                    <h3 class="agent-sub">Personal</h3>
                    <div class="agent-grid">
                        <div><label class="form-label" for="af_gender">Gender</label>
                            <select id="af_gender" name="gender" class="form-select"><option value="">Not given</option>
                                @foreach(['male' => 'Male', 'female' => 'Female', 'other' => 'Other', 'prefer_not_to_say' => 'Prefer not to say'] as $key => $label)<option value="{{ $key }}" @selected($v('gender') === $key)>{{ $label }}</option>@endforeach
                            </select></div>
                        <div><label class="form-label" for="af_dob">Date of birth</label><input id="af_dob" type="date" name="date_of_birth" value="{{ $date($v('date_of_birth')) }}" class="form-control"></div>
                        <div><label class="form-label" for="af_nid">ID or passport number</label><input id="af_nid" name="national_id" value="{{ $v('national_id') }}" class="form-control" maxlength="50"></div>
                        <div><label class="form-label" for="af_emerg">Emergency contact</label><input id="af_emerg" name="emergency_contact" value="{{ $v('emergency_contact') }}" class="form-control" maxlength="150" placeholder="Name and phone"></div>
                        <div class="agent-span-all"><label class="form-label" for="af_addr">Address</label><input id="af_addr" name="address" value="{{ $v('address') }}" class="form-control" maxlength="500"></div>
                    </div>
                </div>

                <div data-show-for="employee">
                    <h3 class="agent-sub">Employment</h3>
                    <div class="agent-grid">
                        <div><label class="form-label" for="af_emp">Employment</label>
                            <select id="af_emp" name="employment_type" class="form-select"><option value="">Not given</option><option value="full_time" @selected($v('employment_type') === 'full_time')>Full time</option><option value="part_time" @selected($v('employment_type') === 'part_time')>Part time</option></select></div>
                        <div><label class="form-label" for="af_start">Started</label><input id="af_start" type="date" name="start_date" value="{{ $date($v('start_date')) }}" class="form-control"></div>
                        <div><label class="form-label" for="af_prob">Probation (months)</label><input id="af_prob" type="number" min="0" max="24" name="probation_period" value="{{ $v('probation_period') }}" class="form-control"></div>
                        <div><label class="form-label" for="af_payfreq">Paid</label>
                            <select id="af_payfreq" name="payment_frequency" class="form-select"><option value="">Not given</option>
                                @foreach(['weekly' => 'Weekly', 'bi_weekly' => 'Every two weeks', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly'] as $key => $label)<option value="{{ $key }}" @selected($v('payment_frequency') === $key)>{{ $label }}</option>@endforeach
                            </select></div>
                        <div><label class="form-label" for="af_salary">Base salary a month</label><input id="af_salary" type="number" step="0.01" min="0" name="base_salary" value="{{ $v('base_salary') }}" class="form-control"></div>
                        <div><label class="form-label" for="af_bonus">Bonus rate (%)</label><input id="af_bonus" type="number" step="0.01" min="0" max="100" name="bonus_rate" value="{{ $v('bonus_rate') }}" class="form-control"></div>
                    </div>
                    <fieldset class="mt-4"><legend class="form-label">Benefits</legend>
                        <div class="agent-checks">@foreach(AgentSetup::BENEFITS as $key => $label)<label><input type="checkbox" name="benefits[]" value="{{ $key }}" @checked(in_array($key, $listed('benefits'), true))><span>{{ $label }}</span></label>@endforeach</div>
                    </fieldset>
                </div>

                <div data-show-for="contractor">
                    <h3 class="agent-sub">Contract</h3>
                    <div class="agent-grid">
                        <div><label class="form-label" for="af_ctr">Contract</label>
                            <select id="af_ctr" name="contract_type" class="form-select"><option value="">Not given</option>
                                @foreach(['commission_only' => 'Commission only', 'hourly' => 'Hourly', 'project' => 'Per project', 'retainer' => 'Retainer'] as $key => $label)<option value="{{ $key }}" @selected($v('contract_type') === $key)>{{ $label }}</option>@endforeach
                            </select></div>
                        <div><label class="form-label" for="af_cstart">Contract starts</label><input id="af_cstart" type="date" name="contract_start_date" value="{{ $date($v('contract_start_date')) }}" class="form-control"></div>
                        <div><label class="form-label" for="af_cend">Contract ends</label><input id="af_cend" type="date" name="contract_end_date" value="{{ $date($v('contract_end_date')) }}" class="form-control"></div>
                        <div><label class="form-label" for="af_terms">Payment terms</label>
                            <select id="af_terms" name="payment_terms" class="form-select"><option value="">Not given</option>
                                @foreach(['weekly' => 'Weekly', 'monthly' => 'Monthly', 'milestone' => 'At milestones', 'upon_completion' => 'On completion'] as $key => $label)<option value="{{ $key }}" @selected($v('payment_terms') === $key)>{{ $label }}</option>@endforeach
                            </select></div>
                        <div><label class="form-label" for="af_hourly">Hourly rate</label><input id="af_hourly" type="number" step="0.01" min="0" name="hourly_rate" value="{{ $v('hourly_rate') }}" class="form-control"></div>
                        <div><label class="form-label" for="af_fee">Project fee</label><input id="af_fee" type="number" step="0.01" min="0" name="project_fee" value="{{ $v('project_fee') }}" class="form-control"></div>
                    </div>
                </div>

                <h3 class="agent-sub">Payouts and targets</h3>
                <div class="agent-grid">
                    <div class="agent-span-2"><label class="form-label" for="af_bank">Bank account (for payouts)</label><input id="af_bank" name="bank_account" value="{{ $v('bank_account') }}" class="form-control" maxlength="255" placeholder="Bank, branch, account number"></div>
                    <div><label class="form-label" for="af_target">Sales target</label><input id="af_target" type="number" step="0.01" min="0" name="sales_target" value="{{ $v('sales_target') }}" class="form-control"></div>
                </div>

                <div data-show-for="employee contractor">
                    <h3 class="agent-sub">Background</h3>
                    <div class="agent-grid">
                        <div><label class="form-label" for="af_exp">Years of experience</label><input id="af_exp" type="number" min="0" max="70" name="years_experience" value="{{ $v('years_experience') }}" class="form-control"></div>
                        <div><label class="form-label" for="af_prev">Previous employer</label><input id="af_prev" name="previous_employer" value="{{ $v('previous_employer') }}" class="form-control" maxlength="150"></div>
                        <div class="agent-span-2"><label class="form-label" for="af_li">LinkedIn</label><input id="af_li" type="url" name="linkedin_profile" value="{{ $v('linkedin_profile') }}" class="form-control" placeholder="https://"></div>
                        <div class="agent-span-2"><label class="form-label" for="af_photo">Photo</label><input id="af_photo" type="file" name="profile_photo" accept="image/*" class="form-control">@if($agent?->profile_photo)<small class="form-text">A photo is on file; choose one to replace it.</small>@endif</div>
                        <div class="agent-span-2"><label class="form-label" for="af_cv">CV (PDF or Word)</label><input id="af_cv" type="file" name="resume" accept=".pdf,.doc,.docx" class="form-control">@if($agent?->resume)<small class="form-text">A CV is on file; choose one to replace it.</small>@endif</div>
                    </div>
                </div>

                <fieldset class="mt-4"><legend class="form-label">Specialises in</legend>
                    <div class="agent-checks">@foreach(AgentSetup::SPECIALIZATIONS as $key => $label)<label><input type="checkbox" name="specializations[]" value="{{ $key }}" @checked(in_array($key, $listed('specializations'), true))><span>{{ $label }}</span></label>@endforeach</div>
                </fieldset>

                <h3 class="agent-sub">Notes for the file</h3>
                <div class="agent-grid">
                    <div class="agent-span-2"><label class="form-label" for="af_certs">Certifications</label><textarea id="af_certs" name="certifications" rows="3" maxlength="1000" class="form-control">{{ $v('certifications') }}</textarea></div>
                    <div class="agent-span-2"><label class="form-label" for="af_refs">References</label><textarea id="af_refs" name="references" rows="3" maxlength="2000" class="form-control">{{ $v('references') }}</textarea></div>
                    <div class="agent-span-2"><label class="form-label" for="af_job">Role description</label><textarea id="af_job" name="job_description" rows="3" maxlength="2000" class="form-control">{{ $v('job_description') }}</textarea></div>
                    <div class="agent-span-2"><label class="form-label" for="af_comp">Pay notes</label><textarea id="af_comp" name="compensation_notes" rows="3" maxlength="1000" class="form-control">{{ $v('compensation_notes') }}</textarea></div>
                </div>
            </details>

            {{-- 6. Notes --}}
            <section class="tenant-panel tenant-panel--padded agent-section">
                <div class="agent-step"><span class="agent-step-no">6</span><div><h2>Notes</h2><p>Anything else your team should know. Optional.</p></div></div>
                <textarea id="af_notes" name="notes" rows="3" maxlength="2000" class="form-control" aria-label="Notes">{{ $v('notes') }}</textarea>
            </section>

            <div class="agent-form-actions">
                <a href="{{ $back }}" class="btn btn-light">Cancel</a>
                <button type="submit" class="btn btn-primary">{{ $agent ? 'Save changes' : 'Add agent' }}</button>
            </div>
        </form>
    </div>
</div>
@endsection
