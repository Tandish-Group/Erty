<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\BusinessRole;
use App\Models\User;
use App\Services\Agents\AgentProfileService;
use App\Services\Agents\AgentTeams;
use Illuminate\Support\Facades\{Artisan, DB, Mail};
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * My team: a lead agent who signs in adds their own sub-agents, builds team roles from rights they hold, and
 * sets each sub-agent's share of their commission. The owner is told and sees the roles.
 */
class MyTeamTest extends TestCase
{
    private User $owner;
    private User $leadUser;
    private Agent $lead;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'myteam_test', 'database.connections.myteam_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ], 'mail.default' => 'array']);
        Artisan::call('migrate', ['--force' => true]);
        Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
        User::query()->update(['must_change_password' => false]);
        $this->owner = User::where('email', 'owner@demo.erty.test')->firstOrFail();
        // The demo's Leasing / CRM Agent leads a team: 6% on the team's units, 50% to the sub-agent by default.
        $this->leadUser = User::where('email', 'test.' . Str::slug('Leasing / CRM Agent', '.') . '@erty.test')->firstOrFail();
        $this->actingAs($this->owner);
        $this->lead = app(AgentProfileService::class)->ensureFor($this->leadUser);
        $this->lead->forceFill(['has_team' => true, 'override_rate' => 6, 'team_split_pct' => 50, 'reports_to_agent_id' => null])->save();
    }

    private function teamRole(array $permissions = ['crm_management' => ['view'], 'lead_management' => ['view', 'edit']]): BusinessRole
    {
        $this->actingAs($this->leadUser)->post('/my-agent/team/roles', ['name' => 'Leasing assistant', 'permissions' => $permissions])
            ->assertRedirect('/my-agent/team')->assertSessionHasNoErrors();

        return BusinessRole::where('name', 'Leasing assistant')->firstOrFail();
    }

    public function test_only_a_lead_with_a_team_opens_my_team(): void
    {
        $this->actingAs($this->leadUser)->get('/my-agent/team')->assertOk()->assertSee("'s team", false)->assertSee('Add a sub-agent');
        $this->actingAs($this->leadUser)->get('/my-agent')->assertOk()->assertSee('My team (0)');
        $caretaker = User::where('email', 'test.caretaker@erty.test')->firstOrFail();
        $this->actingAs($caretaker)->get('/my-agent/team')->assertForbidden();
    }

    public function test_team_roles_hold_only_the_leads_own_rights_and_are_limited_to_their_units(): void
    {
        $page = $this->actingAs($this->leadUser)->get('/my-agent/team/roles/new')->assertOk();
        $page->assertDontSee('permissions[subaccount_management]', false)->assertDontSee('permissions[expense_management]', false);
        $role = $this->teamRole();
        $this->assertSame(BusinessRole::SCOPE_ASSIGNED, $role->property_scope);
        $this->assertSame($this->lead->id, (int) $role->agent_id);

        // A right the lead does not have is refused.
        $this->actingAs($this->leadUser)->post('/my-agent/team/roles', ['name' => 'Too much', 'permissions' => ['expense_management' => ['view', 'approve']]])
            ->assertSessionHasErrors('permissions');
        // The owner sees the role, marked as the lead's.
        $this->actingAs($this->owner)->get('/business_account/team')->assertOk()->assertSee('Team role of ' . $this->lead->display_name);
    }

    public function test_the_lead_adds_sub_agents_sets_shares_and_the_owner_is_told(): void
    {
        Mail::fake();
        $role = $this->teamRole();
        $this->actingAs($this->leadUser)->post('/my-agent/team', [
            'agent_type' => 'contractor', 'first_name' => 'Wanjiru', 'last_name' => 'K', 'email' => 'wanjiru.sub@example.test', 'phone' => '+254700000111',
            'split' => '70', 'signs_in' => '1', 'business_role_id' => $role->id,
        ])->assertRedirect('/my-agent/team')->assertSessionHasNoErrors();
        $this->actingAs($this->leadUser)->post('/my-agent/team', [
            'agent_type' => 'employee', 'first_name' => 'Otis', 'last_name' => 'M', 'email' => 'otis.sub@example.test', 'phone' => '+254700000222', 'split' => '40',
        ])->assertSessionHasNoErrors();

        $wanjiru = Agent::where('email', 'wanjiru.sub@example.test')->firstOrFail();
        $login = User::findOrFail($wanjiru->user_id);
        $this->assertSame($this->lead->id, (int) $wanjiru->reports_to_agent_id);
        $this->assertFalse((bool) $wanjiru->has_team, 'one level: sub-agents have no sub-agents');
        $this->assertSame($role->id, (int) $login->business_role_id);
        $this->assertTrue((bool) $login->is_sub_account);
        $this->assertEquals(70, app(AgentTeams::class)->splitFor($wanjiru->id, today()));
        $this->assertNull(Agent::where('email', 'otis.sub@example.test')->value('user_id'), 'no sign-in unless asked');
        $this->assertSame(2, DB::table('notifications')->where('notifiable_id', $this->owner->id)->where('data', 'like', '%team.sub_agent_added%')->count());

        $page = $this->actingAs($this->leadUser)->get('/my-agent/team')->assertOk();
        $page->assertSee('Wanjiru K')->assertSee('Leasing assistant')->assertSee('70%')->assertSee('4.2%');

        // A new share applies from today; switching someone off stops their sign-in.
        $this->actingAs($this->leadUser)->put('/my-agent/team/members/' . $wanjiru->profile_route_token, [
            'phone' => '+254700000111', 'split' => '60', 'active' => '0', 'business_role_id' => $role->id,
        ])->assertRedirect('/my-agent/team')->assertSessionHasNoErrors();
        $this->assertEquals(60, app(AgentTeams::class)->splitFor($wanjiru->id, today()));
        $this->assertFalse((bool) $wanjiru->fresh()->is_active);
        $this->assertSame('suspended', $wanjiru->fresh()->status, 'a status the agents table accepts');
        $this->assertTrue((bool) $login->fresh()->is_suspended);
    }

    public function test_a_lead_cannot_touch_another_leads_people_or_roles(): void
    {
        $role = $this->teamRole();
        $other = Agent::where('id', '!=', $this->lead->id)->whereNull('reports_to_agent_id')->firstOrFail();
        $this->actingAs($this->leadUser)->get('/my-agent/team/members/' . $other->profile_route_token)->assertRedirect(); // not theirs: not found
        $ownerRole = BusinessRole::whereNull('agent_id')->firstOrFail();
        $this->actingAs($this->leadUser)->get('/my-agent/team/roles/' . $ownerRole->id)->assertSessionHasErrors('business_role_id');
        $this->actingAs($this->leadUser)->post('/my-agent/team', [
            'agent_type' => 'employee', 'first_name' => 'X', 'last_name' => 'Y', 'email' => 'xy@example.test', 'phone' => '1', 'split' => '50',
            'signs_in' => '1', 'business_role_id' => $ownerRole->id,
        ])->assertSessionHasErrors('business_role_id');
        $this->assertNotNull($role);
    }

    private function subAgent(): Agent
    {
        $role = $this->teamRole();
        $this->actingAs($this->leadUser)->post('/my-agent/team', [
            'agent_type' => 'contractor', 'first_name' => 'Wanjiru', 'last_name' => 'Sub', 'email' => 'wanjiru.sub@example.test', 'phone' => '+254700000111',
            'split' => '70', 'signs_in' => '1', 'business_role_id' => $role->id,
        ])->assertSessionHasNoErrors();

        return Agent::where('email', 'wanjiru.sub@example.test')->firstOrFail();
    }

    public function test_agents_pull_their_own_commission_statement_and_a_lead_their_teams(): void
    {
        $sub = $this->subAgent();
        $other = Agent::where('id', '!=', $this->lead->id)->where('id', '!=', $sub->id)->whereNull('reports_to_agent_id')->firstOrFail();

        // The dashboard links to the statement and its downloads.
        $this->actingAs($this->leadUser)->get('/my-agent')->assertOk()->assertSee('reports/commission-statement', false)->assertSee('format=xlsx', false);

        // Their own statement, on screen and as Excel and PDF, without the general "download reports" right.
        $this->assertFalse($this->leadUser->hasBusinessPermission('reports', 'export'));
        $page = $this->actingAs($this->leadUser)->get('/reports/commission-statement')->assertOk();
        $page->assertSee('Rent collected on ' . $this->lead->display_name, false)->assertSee('Team terms', false);
        $this->get('/reports/commission-statement?format=xlsx')->assertOk()->assertHeader('content-disposition');
        $this->get('/reports/commission-statement?format=pdf')->assertOk()->assertHeader('content-type', 'application/pdf');

        // A lead can open a sub-agent's statement; not another agent's (it falls back to their own).
        $this->get('/reports/commission-statement?agent=' . $sub->id)->assertOk()->assertSee('Rent collected on ' . $sub->display_name, false);
        $this->get('/reports/commission-statement?agent=' . $other->id)->assertOk()
            ->assertSee('Rent collected on ' . $this->lead->display_name, false)->assertDontSee('Rent collected on ' . $other->display_name, false);

        // The sub-agent sees their own, worded for them, and cannot open their lead's.
        $subUser = User::findOrFail($sub->user_id);
        $this->actingAs($subUser)->get('/reports/commission-statement')->assertOk()
            ->assertSee('Rent collected on ' . $sub->display_name, false)->assertSee('70% of ' . $this->lead->display_name, false);
        $this->get('/reports/commission-statement?agent=' . $this->lead->id)->assertDontSee('Rent collected on ' . $this->lead->display_name, false);

        // The owner picks any agent.
        $this->actingAs($this->owner)->get('/reports/commission-statement?agent=' . $other->id)->assertOk()->assertSee('Rent collected on ' . $other->display_name, false);
    }

    public function test_the_agents_report_shows_an_agent_only_themselves_and_their_team(): void
    {
        $sub = $this->subAgent();
        $other = Agent::where('id', '!=', $this->lead->id)->where('id', '!=', $sub->id)->whereNull('reports_to_agent_id')->firstOrFail();
        // Commission this year for the lead and for another agent.
        foreach ([$this->lead->id, $other->id] as $i => $agentId) {
            DB::table('commission_entries')->insert(['business_id' => $this->owner->id, 'kind' => 'payment', 'beneficiary_type' => 'agent', 'agent_id' => $agentId,
                'earned_by_agent_id' => $agentId, 'entitlement' => 'agent', 'collected_on' => today()->toDateString(), 'basis_amount' => 1000,
                'amount' => 100, 'currency' => 'KES', 'status' => 'earned', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->actingAs($this->leadUser);
        $result = app(\App\Services\Reports\Reports\AgentsReport::class)->build(\App\Services\Reports\ReportFilters::make('this_year'), $this->leadUser);
        $names = collect($result->sections[0]['rows'])->pluck('agent')->all();
        $allowed = [trim($this->lead->first_name . ' ' . $this->lead->last_name), trim($sub->first_name . ' ' . $sub->last_name)];
        $this->assertNotEmpty($names);
        $this->assertSame([], array_values(array_diff($names, $allowed)), 'no other agent\'s figures');

        // The owner still sees everyone.
        $this->actingAs($this->owner);
        $all = app(\App\Services\Reports\Reports\AgentsReport::class)->build(\App\Services\Reports\ReportFilters::make('this_year'), $this->owner);
        $this->assertGreaterThan(count($names), count($all->sections[0]['rows']));
    }
}
