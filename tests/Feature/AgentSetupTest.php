<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\User;
use App\Services\Agents\AgentTeams;
use Illuminate\Support\Facades\{Artisan, DB};
use Tests\TestCase;

/**
 * The agent form (Agents → Add / Edit): kinds, agencies with sub-agents, one level of teams, who is paid for a
 * team's work, and the HR details it still collects.
 */
class AgentSetupTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'agentsetup_test', 'database.connections.agentsetup_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ], 'mail.default' => 'array']);
        Artisan::call('migrate', ['--force' => true]);
        Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
        User::query()->update(['must_change_password' => false]);
        $this->owner = User::where('email', 'owner@demo.erty.test')->firstOrFail();
        $this->actingAs($this->owner);
    }

    private function agency(array $extra = []): Agent
    {
        $this->post('/agents', $extra + [
            'agent_type' => 'agency', 'company_name' => 'Savannah Realty', 'contact_person_name' => 'Amina Otieno',
            'contact_person_email' => 'amina@savannah.example', 'contact_person_phone' => '+254700100200', 'agency_license' => 'EARB-123',
            'has_team' => '1', 'override_rate' => '8', 'team_split_pct' => '60', 'team_pays_to' => 'lead',
            'commission_type' => 'sales_value', 'commission_rate' => '5',
            // A browser sends the optional fields it left blank as empty strings.
            'sales_target' => '', 'years_experience' => '', 'bank_account' => '', 'notes' => '', 'certifications' => '',
        ])->assertRedirect()->assertSessionHasNoErrors();

        return Agent::where('company_name', 'Savannah Realty')->firstOrFail();
    }

    public function test_the_form_opens_and_an_agency_with_sub_agents_is_added(): void
    {
        $this->get('/agents/onboarding')->assertOk()->assertSee('Add an agent or agency')->assertSee('Has sub-agents')->assertSee('Employment &amp; HR details', false);
        $agency = $this->agency();

        $this->assertSame('Savannah Realty', $agency->display_name);
        $this->assertSame('Savannah Realty', $agency->full_name, 'no "Agency" placeholder surname');
        $this->assertTrue($agency->has_team);
        $this->assertEquals(8, $agency->override_rate);
        $this->assertSame('lead', app(AgentTeams::class)->paysTo($agency->id, today()));
        $this->assertTrue(DB::table('commission_agreements')->where('agent_id', $agency->id)->where('entitlement', 'primary_on_delegated')
            ->where('sharing', 'share_of_pool')->where('sub_share_pct', 60)->exists(), 'the team rate is shared with sub-agents');
        $this->get('/agents/profile/' . $agency->profile_route_token)->assertOk()->assertSee('Team')->assertSee('The agency or lead, who pays their people');
    }

    public function test_a_staff_agent_joins_a_team_with_hr_details_and_teams_are_one_level(): void
    {
        $agency = $this->agency();
        $this->post('/agents', [
            'agent_type' => 'employee', 'first_name' => 'Brian', 'last_name' => 'Kip', 'email' => 'brian@savannah.example', 'phone' => '+254700300400',
            'reports_to_agent_id' => $agency->id, 'base_salary' => '30000', 'bank_account' => 'KCB Westlands 1234', 'benefits' => ['health_insurance'],
            'date_of_birth' => '1994-05-01', 'national_id' => '30111222',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $brian = Agent::where('email', 'brian@savannah.example')->firstOrFail();
        $this->assertSame($agency->id, (int) $brian->reports_to_agent_id);
        $this->assertEquals(30000, $brian->base_salary);
        $this->assertSame(['health_insurance'], $brian->benefits);
        $this->assertSame('30111222', $brian->national_id);

        // A sub-agent cannot lead a team, and nobody can join a team whose agent has no sub-agents.
        $this->put('/agents/profile/' . $brian->profile_route_token, ['agent_type' => 'employee', 'first_name' => 'Brian', 'last_name' => 'Kip',
            'email' => 'brian@savannah.example', 'phone' => '+254700300400', 'has_team' => '1', 'override_rate' => '5', 'team_split_pct' => '50', 'team_pays_to' => 'agents',
            'reports_to_agent_id' => $agency->id])->assertRedirect();
        $this->assertTrue($brian->fresh()->has_team, 'ticking "has sub-agents" makes Brian a lead in his own right');
        $this->assertNull($brian->fresh()->reports_to_agent_id, '…and takes him out of the agency\'s team: never both');
        $this->post('/agents', ['agent_type' => 'contractor', 'first_name' => 'Cate', 'last_name' => 'N', 'email' => 'cate@savannah.example', 'phone' => '1',
            'reports_to_agent_id' => $agency->id])->assertSessionHasNoErrors();
        $plain = Agent::where('has_team', false)->whereNull('reports_to_agent_id')->where('id', '!=', $brian->id)->firstOrFail();
        $this->post('/agents', ['agent_type' => 'contractor', 'first_name' => 'Ann', 'last_name' => 'W', 'email' => 'ann@x.example', 'phone' => '1',
            'reports_to_agent_id' => $plain->id])->assertSessionHasErrors('reports_to_agent_id');
        // An agency still leading people cannot drop its team.
        $this->put('/agents/profile/' . $agency->profile_route_token, ['agent_type' => 'agency', 'company_name' => 'Savannah Realty', 'contact_person_name' => 'Amina Otieno',
            'contact_person_email' => 'amina@savannah.example', 'contact_person_phone' => '+254700100200', 'has_team' => '0'])->assertSessionHasErrors('has_team');
    }

    public function test_editing_who_is_paid_applies_from_today(): void
    {
        $agency = $this->agency();
        DB::table('agent_team_pay_rules')->where('agent_id', $agency->id)->update(['effective_from' => today()->subMonth()->toDateString()]);
        $this->get('/agents/profile/' . $agency->profile_route_token . '/edit')->assertOk()->assertSee('Edit Savannah Realty');
        $this->put('/agents/profile/' . $agency->profile_route_token, ['agent_type' => 'agency', 'company_name' => 'Savannah Realty', 'contact_person_name' => 'Amina Otieno',
            'contact_person_email' => 'amina@savannah.example', 'contact_person_phone' => '+254700100200',
            'has_team' => '1', 'override_rate' => '8', 'team_split_pct' => '60', 'team_pays_to' => 'agents'])->assertRedirect()->assertSessionHasNoErrors();

        $teams = app(AgentTeams::class);
        $this->assertSame('agents', $teams->paysTo($agency->id, today()));
        $this->assertSame('lead', $teams->paysTo($agency->id, today()->subDay()), 'earlier collections keep the earlier rule');
    }

    public function test_agents_settings_is_gone_and_the_list_sends_no_hr_details(): void
    {
        $this->get('/agents/settings')->assertRedirect();
        $agency = $this->agency(['bank_account' => 'Secret bank 999']);
        $json = $this->getJson('/agents/data')->assertOk()->json('data');
        $row = collect($json)->firstWhere('full_name', 'Savannah Realty');
        $this->assertSame('Agency', $row['kind']);
        $this->assertArrayNotHasKey('bank_account', $row);
        $this->assertArrayNotHasKey('base_salary', $row);
        $this->assertStringNotContainsString('Secret bank', json_encode($json));
    }
}
