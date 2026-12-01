<?php

namespace App\Services\Agents;

use App\Models\Agent;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Creating and editing agents, the same way from every door: Agents → Add / Edit, Team & roles ("also an
 * agent"), and a lead adding their own sub-agents (My team). Kinds: a staff agent (employee), an independent
 * agent (contractor) or an agency. An agent or agency can have sub-agents (has_team), one level deep.
 */
class AgentSetup
{
    public const BENEFITS = ['health_insurance' => 'Health insurance', 'transport_allowance' => 'Transport allowance', 'phone_allowance' => 'Phone allowance',
        'pension' => 'Pension', 'paid_leave' => 'Paid leave', 'training' => 'Training'];
    public const SPECIALIZATIONS = ['residential_sales' => 'Residential sales', 'commercial_sales' => 'Commercial sales', 'luxury_properties' => 'Luxury properties',
        'rental_leasing' => 'Rental & leasing', 'property_management' => 'Property management', 'investment_advisory' => 'Investment advisory'];
    public const COMMISSION_TYPES = ['sales_value' => '% of rent collected', 'net_profit' => '% of rent collected less the property\'s expenses', 'flat_rate' => 'A fixed amount per tenant'];

    public function __construct(private AgentTeams $teams)
    {
    }

    /** Validation rules for the agent form. $agent is the agent being edited; $lead fixes the lead (My team). */
    public function rules(?Agent $agent = null, ?Agent $lead = null, bool $withIdentity = true): array
    {
        $owner = business_owner_id();
        $person = fn ($rule) => 'exclude_if:agent_type,agency|' . $rule;
        $agency = fn ($rule) => 'exclude_unless:agent_type,agency|' . $rule;
        $uniqueEmail = Rule::unique('agents', 'email')->where('created_by', $owner)->whereNull('deleted_at')->ignore($agent?->id);

        return array_filter([
            'agent_type' => ['required', Rule::in(array_keys(Agent::KINDS))],
            // Who they are (the Team door takes these from the invitation instead).
            'first_name' => $withIdentity ? $person('required|string|max:100') : null,
            'last_name' => $withIdentity ? $person('required|string|max:100') : null,
            'email' => $withIdentity ? ['exclude_if:agent_type,agency', 'required', 'email', 'max:150', $uniqueEmail] : null,
            'phone' => $withIdentity ? $person('required|string|max:20') : null,
            'company_name' => $agency('required|string|max:150'),
            'contact_person_name' => $agency('required|string|max:150'),
            'contact_person_email' => $withIdentity ? ['exclude_unless:agent_type,agency', 'required', 'email', 'max:150', Rule::unique('agents', 'email')->where('created_by', $owner)->whereNull('deleted_at')->ignore($agent?->id)] : $agency('nullable|email|max:150'),
            'contact_person_phone' => $agency(($withIdentity ? 'required' : 'nullable') . '|string|max:20'),
            'agency_license' => $agency('nullable|string|max:100'),
            'business_registration_number' => $agency('nullable|string|max:100'),
            'tax_id' => $agency('nullable|string|max:100'),
            'company_address' => $agency('nullable|string|max:500'),
            // Their team: a lead (or agency) has sub-agents; anyone else may belong to one lead's team.
            'has_team' => $lead ? null : 'nullable|boolean',
            'reports_to_agent_id' => $lead ? null : ['exclude_if:has_team,1', 'nullable', 'integer'],
            'team_pays_to' => $lead ? null : ['exclude_unless:has_team,1', 'required', Rule::in(array_keys(AgentTeams::PAYS_TO))],
            'override_rate' => $lead ? null : 'exclude_unless:has_team,1|required|numeric|min:0|max:100',
            'team_model' => $lead ? null : ['exclude_unless:has_team,1', 'nullable', Rule::in(array_keys(Agent::TEAM_MODELS))],
            'team_split_pct' => $lead ? null : 'exclude_unless:has_team,1|exclude_if:team_model,override|required|numeric|min:0|max:100',
            // Their own commission (a lead's sub-agents get a share of the lead's instead, set on My team).
            'commission_type' => $lead ? null : ['nullable', Rule::in(array_keys(self::COMMISSION_TYPES))],
            'commission_rate' => $lead ? null : 'nullable|required_with:commission_type|numeric|min:0' . ((string) request('commission_type') === 'flat_rate' ? '' : '|max:100'),
            // Personal details (people).
            'gender' => $person('nullable|in:male,female,other,prefer_not_to_say'),
            'date_of_birth' => $person('nullable|date|before:today'),
            'national_id' => $person('nullable|string|max:50'),
            'address' => $person('nullable|string|max:500'),
            'emergency_contact' => $person('nullable|string|max:150'),
            // Employment (staff agents).
            'employment_type' => 'exclude_unless:agent_type,employee|nullable|in:full_time,part_time',
            'start_date' => 'exclude_unless:agent_type,employee|nullable|date',
            'probation_period' => 'exclude_unless:agent_type,employee|nullable|integer|min:0|max:24',
            'base_salary' => 'exclude_unless:agent_type,employee|nullable|numeric|min:0',
            'bonus_rate' => 'exclude_unless:agent_type,employee|nullable|numeric|min:0|max:100',
            'payment_frequency' => 'exclude_unless:agent_type,employee|nullable|in:weekly,bi_weekly,monthly,quarterly',
            'sales_target' => 'nullable|numeric|min:0',
            'benefits' => 'exclude_unless:agent_type,employee|nullable|array',
            'benefits.*' => Rule::in(array_keys(self::BENEFITS)),
            'bank_account' => 'nullable|string|max:255',
            'compensation_notes' => 'nullable|string|max:1000',
            // Contract (independent agents).
            'contract_type' => 'exclude_unless:agent_type,contractor|nullable|in:hourly,project,retainer,commission_only',
            'contract_start_date' => 'exclude_unless:agent_type,contractor|nullable|date',
            'contract_end_date' => 'exclude_unless:agent_type,contractor|nullable|date|after:contract_start_date',
            'hourly_rate' => 'exclude_unless:agent_type,contractor|nullable|numeric|min:0',
            'project_fee' => 'exclude_unless:agent_type,contractor|nullable|numeric|min:0',
            'payment_terms' => 'exclude_unless:agent_type,contractor|nullable|in:weekly,monthly,milestone,upon_completion',
            // Background.
            'specializations' => 'nullable|array',
            'specializations.*' => Rule::in(array_keys(self::SPECIALIZATIONS)),
            'job_description' => 'nullable|string|max:2000',
            'years_experience' => 'nullable|integer|min:0|max:70',
            'previous_employer' => 'nullable|string|max:150',
            'linkedin_profile' => 'nullable|url|max:255',
            'certifications' => 'nullable|string|max:1000',
            'references' => 'nullable|string|max:2000',
            'notes' => 'nullable|string|max:2000',
            'profile_photo' => 'nullable|image|max:2048',
            'resume' => 'nullable|file|mimes:pdf,doc,docx|max:5120',
        ], fn ($rule) => $rule !== null);
    }

    /** Create an agent. $lead set: a lead adding their own sub-agent (My team). */
    public function create(array $data, ?Agent $lead = null, ?int $userId = null): Agent
    {
        return DB::transaction(function () use ($data, $lead, $userId) {
            $agent = new Agent();
            $agent->created_by = business_owner_id();
            $agent->status = 'active';
            $agent->is_active = true;
            if ($userId) {
                $agent->user_id = $userId;
            }

            return $this->save($agent, $data, $lead);
        });
    }

    public function update(Agent $agent, array $data, ?Agent $lead = null): Agent
    {
        return DB::transaction(fn () => $this->save($agent, $data, $lead));
    }

    private function save(Agent $agent, array $data, ?Agent $lead): Agent
    {
        $agency = $data['agent_type'] === 'agency';
        $hasTeam = $lead ? false : (bool) ($data['has_team'] ?? false);
        $leadId = $lead?->id ?? ($hasTeam ? null : ((int) ($data['reports_to_agent_id'] ?? 0) ?: null));
        $this->teams->assertPlacement($agent, $leadId, $hasTeam);

        $fields = collect($data)->only([
            'agent_type', 'first_name', 'last_name', 'email', 'phone', 'gender', 'date_of_birth', 'national_id', 'address', 'emergency_contact',
            'company_name', 'agency_license', 'business_registration_number', 'tax_id', 'company_address', 'contact_person_name', 'contact_person_email', 'contact_person_phone',
            'employment_type', 'start_date', 'probation_period', 'base_salary', 'bonus_rate', 'payment_frequency', 'sales_target', 'bank_account', 'compensation_notes',
            'contract_type', 'contract_start_date', 'contract_end_date', 'hourly_rate', 'project_fee', 'payment_terms',
            'job_description', 'years_experience', 'previous_employer', 'linkedin_profile', 'certifications', 'references', 'notes',
        ])->all();
        if ($agency) {
            // An agency's name is its company; its contact person is how Erty reaches it.
            $fields['first_name'] = $data['company_name'] ?? $agent->company_name;
            $fields['last_name'] = '';
            if (array_key_exists('contact_person_email', $data)) {
                $fields['email'] = $data['contact_person_email'] ?: $agent->email;
            }
            if (array_key_exists('contact_person_phone', $data)) {
                $fields['phone'] = $data['contact_person_phone'] ?: $agent->phone;
            }
        }
        // Numbers left blank on the form are stored as 0 (these columns are never empty).
        foreach (['probation_period', 'base_salary', 'bonus_rate', 'sales_target', 'years_experience'] as $number) {
            if (array_key_exists($number, $fields) && $fields[$number] === null) {
                $fields[$number] = 0;
            }
        }
        foreach (['benefits', 'specializations'] as $list) {
            if (array_key_exists($list, $data)) {
                $fields[$list] = $data[$list] ? array_values($data[$list]) : null;
            }
        }
        if (!$agent->start_date && empty($fields['start_date'])) {
            $fields['start_date'] = $data['contract_start_date'] ?? now()->toDateString();
        }
        foreach (['profile_photo' => 'agents/photos', 'resume' => 'agents/resumes'] as $file => $folder) {
            if (($upload = $data[$file] ?? null) instanceof UploadedFile) {
                if ($agent->{$file}) {
                    Storage::disk('public')->delete($agent->{$file});
                }
                $fields[$file] = $upload->store($folder, 'public');
            }
        }

        $agent->fill($fields);
        $agent->phone = $agent->phone ?: '-';
        $agent->forceFill(['reports_to_agent_id' => $leadId, 'has_team' => $hasTeam]);
        if (!$lead) {
            $agent->forceFill([
                'commission_type' => $data['commission_type'] ?? null,
                'commission_rate' => (float) ($data['commission_rate'] ?? 0),
                'override_rate' => $hasTeam ? (float) ($data['override_rate'] ?? 0) : 0,
                'team_split_pct' => $hasTeam ? (float) ($data['team_split_pct'] ?? $agent->team_split_pct ?? 50) : ($agent->team_split_pct ?? 50),
                'team_model' => $hasTeam ? ($data['team_model'] ?? $agent->team_model ?? 'shared') : 'shared',
            ]);
        }
        $agent->save();

        if ($hasTeam && isset($data['team_pays_to'])) {
            $this->teams->setPaysTo($agent, $data['team_pays_to']);
        }

        return $agent->fresh();
    }
}
