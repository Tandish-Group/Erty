<?php

namespace App\Http\Controllers\Business\Agents;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\BusinessRole;
use App\Models\User;
use App\Services\Access\BusinessPermissionService;
use App\Services\Access\PermissionCatalogue;
use App\Services\Access\TeamInvitationService;
use App\Services\Agents\AgentProfileService;
use App\Services\Agents\AgentSetup;
use App\Services\Agents\AgentTeams;
use App\Services\NotificationCenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * My team: a lead agent or agency (has_team) manages their own sub-agents once signed in.
 * - Sub-agents: added with an optional sign-in (an invitation with one of the lead's team roles), their share of
 *   the lead's commission, and switched off when they leave. The owner is told about every new sub-agent.
 * - Team roles: built by the lead from rights the lead holds (never team, roles, account or activity-log rights),
 *   always limited to the units the lead gives them. The owner sees and can edit them under Team & roles.
 * One level: sub-agents cannot have sub-agents.
 */
class MyTeamController extends Controller
{
    /** Rights a lead never hands out: running the business's own team and account stays with the business. */
    private const NOT_FOR_TEAMS = ['subaccount_management', 'role_management', 'account_settings', 'activity_log', 'agent_management'];

    public function __construct(private AgentTeams $teams, private BusinessPermissionService $permissions)
    {
    }

    public function index()
    {
        $lead = $this->lead();
        $members = Agent::where('reports_to_agent_id', $lead->id)->orderByDesc('is_active')->orderBy('first_name')->get();
        $logins = User::with('businessRole:id,name')->whereIn('id', $members->pluck('user_id')->filter())->get()->keyBy('id');
        $units = [
            'residential' => DB::table('complex_residential_units')->whereIn('assigned_agent_id', $members->pluck('id'))->groupBy('assigned_agent_id')->selectRaw('assigned_agent_id, COUNT(*) as n')->pluck('n', 'assigned_agent_id'),
            'commercial' => DB::table('commercial_units')->whereIn('assigned_agent_id', $members->pluck('id'))->groupBy('assigned_agent_id')->selectRaw('assigned_agent_id, COUNT(*) as n')->pluck('n', 'assigned_agent_id'),
        ];

        return view('pages.business.agents.my-team.index', [
            'lead' => $lead,
            'members' => $members,
            'logins' => $logins,
            'units' => $units,
            'splits' => $members->mapWithKeys(fn ($m) => [$m->id => $this->teams->splitFor($m->id, today())]),
            'roles' => BusinessRole::where('agent_id', $lead->id)->withCount('assignedUsers')->orderBy('name')->get(),
            'paysTo' => $this->teams->paysTo($lead->id, today()),
        ]);
    }

    // ─── Sub-agents ──────────────────────────────────────────────────────

    public function create()
    {
        $lead = $this->lead();

        return view('pages.business.agents.my-team.member', ['lead' => $lead, 'member' => null, 'login' => null,
            'roles' => $this->teamRoles($lead), 'split' => (float) $lead->team_split_pct]);
    }

    public function store(Request $request, AgentSetup $setup, TeamInvitationService $invitations, AgentProfileService $profiles)
    {
        $lead = $this->lead();
        $data = $request->validate([
            'agent_type' => 'required|in:employee,contractor',
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => ['required', 'email', 'max:150', Rule::unique('agents', 'email')->where('created_by', business_owner_id())->whereNull('deleted_at')],
            'phone' => 'required|string|max:20',
            'split' => [$lead->sharesWithTeam() ? 'required' : 'exclude', 'numeric', 'min:0', 'max:100'],
            'signs_in' => 'nullable|boolean',
            'business_role_id' => ['exclude_unless:signs_in,1', 'required', 'integer'],
            'notes' => 'nullable|string|max:2000',
        ], [], ['split' => 'share', 'business_role_id' => 'team role']);

        $member = DB::transaction(function () use ($data, $lead, $setup, $invitations, $profiles) {
            $agent = $setup->create(collect($data)->only(['agent_type', 'first_name', 'last_name', 'email', 'phone', 'notes'])->all(), $lead);
            if ($lead->sharesWithTeam()) {
                $this->teams->setSplit($agent, (float) $data['split'], 'Set when added to the team');
            }
            if (!empty($data['signs_in'])) {
                $role = $this->teamRole($lead, (int) $data['business_role_id']);
                $user = $invitations->invite(['first_name' => $data['first_name'], 'last_name' => $data['last_name'], 'email' => $data['email'], 'mobile' => $data['phone']], $role);
                $profiles->link($user, $agent);
            }

            return $agent->fresh();
        });
        $this->tellOwner($lead, $member);

        return redirect()->route('business.my_team')->with('success', $member->display_name . ' added to your team.'
            . (!empty($data['signs_in']) ? ' An invitation to sign in was sent to ' . $member->email . '.' : ''));
    }

    public function edit(string $token)
    {
        $lead = $this->lead();
        $member = $this->member($lead, $token);

        return view('pages.business.agents.my-team.member', ['lead' => $lead, 'member' => $member,
            'login' => $member->user_id ? User::find($member->user_id) : null,
            'roles' => $this->teamRoles($lead), 'split' => $this->teams->splitFor($member->id, today())]);
    }

    public function update(Request $request, string $token, TeamInvitationService $invitations, AgentProfileService $profiles)
    {
        $lead = $this->lead();
        $member = $this->member($lead, $token);
        $login = $member->user_id ? User::find($member->user_id) : null;
        $data = $request->validate([
            'phone' => 'required|string|max:20',
            'split' => [$lead->sharesWithTeam() ? 'required' : 'exclude', 'numeric', 'min:0', 'max:100'],
            'active' => 'required|boolean',
            'signs_in' => 'nullable|boolean',
            'business_role_id' => [$login || $request->boolean('signs_in') ? 'required' : 'nullable', 'integer'],
            'notes' => 'nullable|string|max:2000',
        ], [], ['split' => 'share', 'business_role_id' => 'team role']);

        DB::transaction(function () use ($data, $member, $login, $lead, $invitations, $profiles) {
            $member->forceFill(['phone' => $data['phone'], 'notes' => $data['notes'] ?? $member->notes,
                'is_active' => (bool) $data['active'], 'status' => $data['active'] ? 'active' : 'suspended'])->save();
            if ($lead->sharesWithTeam()) {
                $this->teams->setSplit($member, (float) $data['split']);
            }
            if ($login) {
                $role = $this->teamRole($lead, (int) $data['business_role_id']);
                $invitations->guardGrant($role, null);
                $login->forceFill(['business_role_id' => $role->id, 'business_permissions' => null, 'is_suspended' => !$data['active']])->save();
            } elseif (!empty($data['signs_in'])) {
                $role = $this->teamRole($lead, (int) $data['business_role_id']);
                $user = $invitations->invite(['first_name' => $member->first_name, 'last_name' => $member->last_name, 'email' => $member->email, 'mobile' => $member->phone], $role);
                $profiles->link($user, $member);
            }
        });

        return redirect()->route('business.my_team')->with('success', $member->display_name . ' saved.');
    }

    // ─── Team roles ──────────────────────────────────────────────────────

    public function createRole(PermissionCatalogue $catalogue)
    {
        $lead = $this->lead();

        return view('pages.business.agents.my-team.role', ['lead' => $lead, 'role' => null, 'sections' => $this->grantableSections($catalogue)]);
    }

    public function storeRole(Request $request)
    {
        $lead = $this->lead();
        $role = new BusinessRole();
        $role->forceFill(['business_id' => business_owner_id(), 'user_id' => auth()->id(), 'agent_id' => $lead->id, 'color' => 'info',
            'is_active' => true, 'property_scope' => BusinessRole::SCOPE_ASSIGNED, 'department' => 'Sales & leasing']);
        $this->saveRole($request, $role, $lead);

        return redirect()->route('business.my_team')->with('success', 'Team role "' . $role->name . '" created.');
    }

    public function editRole(int $id, PermissionCatalogue $catalogue)
    {
        $lead = $this->lead();

        return view('pages.business.agents.my-team.role', ['lead' => $lead, 'role' => $this->teamRole($lead, $id), 'sections' => $this->grantableSections($catalogue)]);
    }

    public function updateRole(Request $request, int $id)
    {
        $lead = $this->lead();
        $role = $this->teamRole($lead, $id);
        $this->saveRole($request, $role, $lead);

        return redirect()->route('business.my_team')->with('success', 'Team role "' . $role->name . '" saved. It applies to your sub-agents on their next page.');
    }

    private function saveRole(Request $request, BusinessRole $role, Agent $lead): void
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('business_roles', 'name')->where('business_id', business_owner_id())->ignore($role->id)],
            'description' => 'nullable|string|max:500',
            'permissions' => 'nullable|array',
        ], [], ['name' => 'role name']);
        // The form sends permissions[group][] = action; the normaliser reads permissions[group][action].
        $submitted = collect($data['permissions'] ?? [])->map(fn ($actions) => is_array($actions) && array_is_list($actions) ? array_fill_keys($actions, true) : $actions)->all();
        $permissions = $this->permissions->normalize($submitted);
        $grantable = $this->grantable();
        if (!$permissions) {
            throw ValidationException::withMessages(['permissions' => 'Tick at least one thing this role can do.']);
        }
        if (!$this->permissions->isSubset($permissions, $grantable)) {
            throw ValidationException::withMessages(['permissions' => 'A team role can only include rights you have yourself.']);
        }
        $role->forceFill(['name' => $data['name'], 'description' => $data['description'] ?? null, 'permissions' => $permissions])->save();
    }

    // ─── Helpers ─────────────────────────────────────────────────────────

    /** The signed-in person's own agent profile, when it leads a team. */
    private function lead(): Agent
    {
        $agent = AgentProfileService::current(auth()->user());
        abort_unless($agent && $agent->has_team && $agent->is_active && !$agent->reports_to_agent_id, 403, 'My team is for agents and agencies with their own sub-agents.');

        return $agent;
    }

    private function member(Agent $lead, string $token): Agent
    {
        $member = Agent::fromProfileToken($token);
        abort_unless((int) $member->reports_to_agent_id === (int) $lead->id, 404);

        return $member;
    }

    private function teamRoles(Agent $lead)
    {
        return BusinessRole::where('business_id', business_owner_id())->where('agent_id', $lead->id)->where('is_active', true)->orderBy('name')->get();
    }

    private function teamRole(Agent $lead, int $id): BusinessRole
    {
        $role = BusinessRole::where('business_id', business_owner_id())->where('agent_id', $lead->id)->find($id);
        if (!$role) {
            throw ValidationException::withMessages(['business_role_id' => 'Choose one of your team roles.']);
        }

        return $role;
    }

    /** The rights this lead may put in a team role: their own, without the business's own team and account rights. */
    private function grantable(): array
    {
        $own = $this->permissions->permissionsFor(auth()->user());
        $all = ($own['*'] ?? null) === ['*']
            ? collect($this->permissions->visibleDefinitions())->mapWithKeys(fn ($d) => [$d['group'] => $d['permissions'] ?? []])->all()
            : $own;

        return array_diff_key($all, array_flip(self::NOT_FOR_TEAMS));
    }

    private function grantableSections(PermissionCatalogue $catalogue): array
    {
        $grantable = $this->grantable();

        return collect($catalogue->sections())->map(function ($section) use ($grantable) {
            $section['groups'] = collect($section['groups'])->filter(fn ($g) => !empty($grantable[$g['group']]))
                ->map(function ($g) use ($grantable) {
                    $g['actions'] = array_values(array_filter($g['actions'], fn ($a) => in_array($a['key'], $grantable[$g['group']], true)));
                    return $g;
                })->filter(fn ($g) => $g['actions'])->values()->all();

            return $section;
        })->filter(fn ($section) => $section['groups'])->values()->all();
    }

    private function tellOwner(Agent $lead, Agent $member): void
    {
        $center = app(NotificationCenter::class);
        $owner = $center->ownerUser(business_owner_id());
        $center->deliver(collect([$owner]), [
            'kind' => 'team.sub_agent_added', 'icon' => 'people', 'tone' => 'info',
            'title' => $lead->display_name . ' added a sub-agent: ' . $member->display_name,
            'body' => 'They work on the units ' . $lead->display_name . ' gives them' . ($member->user_id ? ', and were invited to sign in.' : '.')
                . ($lead->sharesWithTeam()
                    ? ' Their pay is a share of ' . $lead->display_name . '\'s commission. You can change their access under Team & roles.'
                    : ' They earn their own commission: set it on their profile (Edit), or they earn none.'),
            'url' => route('agent_management.profile', $member->profile_route_token),
        ]);
    }
}
