<?php

namespace App\Http\Controllers\Business\Agents;


use App\Models\BusinessRole;
use App\Services\Agents\AgentProfileService;
use App\Services\Access\TeamInvitationService;
use App\Models\Lead;
use App\Models\Agent;
use App\Models\LeadTask;
use App\Models\Complex;
use App\Models\TenantManagement;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Services\Agents\AgentStatisticsService;

class AgentManagementController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(AgentStatisticsService $agentStatsService)
    {
        $userId = business_owner_id();

        $agentStats = $agentStatsService->getDashboardStats($userId);
        // Inviting an agent who signs in creates a team member, so it needs that permission too.
        $canInviteLogin = auth()->user()->hasBusinessPermission('agent_management', 'invite')
            && auth()->user()->hasBusinessPermission('subaccount_management', 'create');
        $teamRoles = $canInviteLogin ? BusinessRole::forBusiness($userId)->where('is_active', true)->orderBy('name')->get(['id', 'name']) : collect();

        return view('pages.business.crm.agent_management.index', compact(
            'agentStats', 'canInviteLogin', 'teamRoles'
        ));
    }

    /** Add an agent or agency (Agents → Add): the shared agent form. */
    public function onboardAgent(\App\Services\Agents\AgentTeams $teams)
    {
        return view('pages.business.agents.form', ['agent' => null, 'leads' => $teams->leads(business_owner_id()), 'paysTo' => 'agents']);
    }

    /** Edit an agent's details, team and commission (the same form). */
    public function edit(string $encryptedId, \App\Services\Agents\AgentTeams $teams)
    {
        $agent = Agent::fromProfileToken($encryptedId);

        return view('pages.business.agents.form', [
            'agent' => $agent,
            'leads' => $teams->leads(business_owner_id())->reject(fn ($lead) => $lead->id === $agent->id),
            'paysTo' => $teams->paysTo($agent->id, today()),
        ]);
    }

    public function update(Request $request, string $encryptedId, \App\Services\Agents\AgentSetup $setup)
    {
        $agent = Agent::fromProfileToken($encryptedId);
        $data = $request->validate($setup->rules($agent));
        $agent = $setup->update($agent, $data + $request->only(['profile_photo', 'resume']));

        return redirect()->route('agent_management.profile', $agent->profile_route_token)->with('success', $agent->display_name . ' saved.');
    }

    /**
     * Get agents data for listing
     */
    public function getAgentsData(Request $request)
    {
        try {
            $query = Agent::query()->where('created_by', business_owner_id());
    
            // Apply status filter
            if ($request->status != '') {
                $query->where('status', $request->status);
            }
    
    
            // Apply search
            if ($request->search != '') {
                $search = $request->search;
                $query->where(function($q) use ($search) {
                    $q->whereLike('first_name', "%{$search}%")
                        ->orWhereLike('last_name', "%{$search}%")
                        ->orWhereLike('email', "%{$search}%")
                        ->orWhereLike('phone', "%{$search}%");
                });
            }
    
            // Apply ordering
            if ($request->has('order')) {
                $orderColumn = $request->order[0]['column'];
                $orderDir = $request->order[0]['dir'];
    
                $columns = ['id', 'first_name', 'agent_type', 'status', 'created_at'];
                if (isset($columns[$orderColumn])) {
                    $query->orderBy($columns[$orderColumn], $orderDir);
                }
            } else {
                $query->orderBy('created_at', 'desc');
            }
    
            // Apply pagination
            $start = $request->start ?? 0;
            $length = $request->length ?? 25;
            $agents = $query->skip($start)->take($length)->get();
    
            // Use an opaque URL-safe token for profile links instead of exposing
            // sequential database IDs in the listing response.
            // Only what the list shows: no HR or bank details leave the server here.
            $agents->load('reportsTo:id,first_name,last_name,company_name,agent_type');
            $openLeads = \App\Services\Crm\LeadPipeline::open()->whereIn('assigned_agent_id', $agents->pluck('id'))
                ->groupBy('assigned_agent_id')->selectRaw('assigned_agent_id, COUNT(*) as n')->pluck('n', 'assigned_agent_id');
            $agents = $agents->map(fn (Agent $agent) => [
                'encrypted_id' => $agent->profile_route_token,
                'full_name' => $agent->display_name,
                'first_name' => $agent->first_name,
                'last_name' => $agent->last_name,
                'kind' => Agent::KINDS[$agent->agent_type] ?? ucfirst((string) $agent->agent_type),
                'lead' => $agent->reportsTo?->display_name,
                'team_size' => Agent::where('reports_to_agent_id', $agent->id)->count(),
                'open_leads' => (int) ($openLeads[$agent->id] ?? 0),
                'status' => $agent->status,
                'start_date' => $agent->start_date,
                'has_login' => (bool) $agent->user_id,
            ]);
    
            // Return plain agent data
            return response()->json([
                'data' => $agents,
                'recordsTotal' => $query->count(),
                'recordsFiltered' => $query->count(),
            ]);
    
        } catch (\Exception $e) {
            Log::error('Error fetching agents data', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
    
            return response()->json([
                'data' => [],
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'error' => 'An error occurred while fetching agents data'
            ]);
        }
    }

    /**
     * Search agents for Select2 AJAX
     */
    public function searchAgents(Request $request)
    {
        try {
            $perPage = 10;
            $page = max(1, (int) $request->input('page', 1));
            $term = $request->input('q', $request->input('term', ''));
    
            // If id(s) provided, return those records (useful for Select2 initial selection)
            if ($request->filled('id')) {
                $ids = is_array($request->id) ? $request->id : explode(',', $request->id);
                $agents = Agent::whereIn('id', $ids)
                    ->where('created_by', business_owner_id())
                    ->where('status', 'active')
                    ->where('is_active', true)
                    ->get();
    
                $results = $agents->map(function ($a) {
                    return [
                        'id' => $a->id,
                        'text' => $a->full_name . ($a->user_id ? ' (team member)' : ''),
                        'email' => $a->email,
                        'phone' => $a->phone,
                    ];
                })->values();
    
                return response()->json(['results' => $results, 'total' => $results->count()]);
            }
    
            $query = Agent::where('created_by', business_owner_id())
                ->where('is_active', true)
                ->where(function ($q) {
                    $q->where('status', 'active')->orWhereNull('status');
                });
            // Agents without a sign-in, for linking to a team member.
            if ($request->boolean('unlinked')) {
                $query->whereNull('user_id');
            }
            // Only agents who sign in can be assigned to properties and units.
            if ($request->boolean('signin')) {
                $query->whereNotNull('user_id');
            }
            // Unit pickers: the agents the signed-in person may assign on this property.
            if ($request->filled('units_of')) {
                $complex = Complex::forBusiness()->where('slug', $request->input('units_of'))->first();
                $allowed = $complex ? app(\App\Services\Agents\AgentAssignmentService::class)->assignableForUnits(auth()->user(), $complex)->pluck('id') : collect();
                $query->whereIn('id', $allowed->all() ?: [0]);
            }
    
            if (!empty($term)) {
                $query->where(function ($q) use ($term) {
                    $q->whereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$term}%"])
                      ->orWhereLike('first_name', "%{$term}%")
                      ->orWhereLike('last_name', "%{$term}%")
                      ->orWhereLike('email', "%{$term}%")
                      ->orWhereLike('phone', "%{$term}%");
                });
            }
    
            $total = $query->count();
            $agents = $query->orderBy('first_name')
                ->skip(($page - 1) * $perPage)
                ->take($perPage)
                ->get();
    
            $results = $agents->map(function ($a) {
                return [
                    'id' => $a->id,
                    'text' => $a->full_name . ($a->user_id ? ' (team member)' : ''),
                    'email' => $a->email,
                    'phone' => $a->phone,
                ];
            })->values();
    
            return response()->json([
                'results' => $results,
                'total' => $total,
            ]);
        } catch (\Exception $e) {
            Log::error('Error searching agents', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return response()->json(['results' => [], 'total' => 0], 500);
        }
    }

    /** Save a new agent or agency from the agent form, then open their profile (invite them to sign in there). */
    public function store(Request $request, \App\Services\Agents\AgentSetup $setup)
    {
        $data = $request->validate($setup->rules());
        $agent = $setup->create($data + $request->only(['profile_photo', 'resume']));

        return redirect()->route('agent_management.profile', $agent->profile_route_token)
            ->with('success', $agent->display_name . ' added.' . ($agent->has_team ? ' Invite them to sign in so they can add their sub-agents.' : ''));
    }

    /**
     * Invite an agent who also signs in: creates a team member (email invitation to set a password)
     * and links a CRM agent profile to them. External agents without a sign-in are added through
     * the onboarding form instead.
     */
    public function inviteAgent(Request $request, TeamInvitationService $invitations, AgentProfileService $agents)
    {
        abort_unless(auth()->user()->hasBusinessPermission('subaccount_management', 'create'), 403, 'Your role does not allow you to invite team members.');
        $ownerId = business_owner_id();

        $data = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => 'required|email|max:150|unique:users,email|unique:agents,email',
            'mobile' => 'required|string|max:20',
            'business_role_id' => ['required', 'integer', Rule::exists('business_roles', 'id')->where('business_id', $ownerId)],
            'commission_rate' => 'nullable|numeric|min:0|max:100',
            'message' => 'nullable|string|max:1000',
        ], [
            'email.unique' => 'This email address already has an account or agent profile.',
        ]);

        $teamRole = BusinessRole::forBusiness($ownerId)->findOrFail($data['business_role_id']);

        $agent = DB::transaction(function () use ($data, $teamRole, $invitations, $agents) {
            $member = $invitations->invite($data, $teamRole);
            $agent = $agents->ensureFor($member);
            $agent->update([
                'commission_rate' => $data['commission_rate'] ?? 0,
                'notes' => $data['message'] ?? null,
            ]);
            return $agent;
        });

        return response()->json([
            'status' => 200,
            'success' => true,
            'message' => "Invitation sent to {$agent->email}. They'll set a password and can then work their leads and tasks.",
            'data' => ['id' => $agent->id, 'email' => $agent->email, 'status' => $agent->status],
        ]);
    }


    /**
     * Show agent profile
     */
    public function showProfile($encryptedId, AgentStatisticsService $agentStatsService)
    {
        $id = null;

        try {
            $id = Agent::idFromProfileRouteToken((string) $encryptedId);

            $agent = Agent::with(['creator'])
            ->where('id', $id)
            ->where('created_by', business_owner_id())
            ->firstOrFail();
    
            // Get agent statistics
            $statistics = $agentStatsService->getAgentStats($agent->id);

            // Calculate performance metrics
            $performanceMetrics = $agentStatsService->getPerformanceMetrics($agent->id);

            // Get agent's leads
            $leads = Lead::where('assigned_agent_id', $agent->id)
                ->with(['assignedAgent', 'complex', 'convertedTenant.tenantProfile'])
                ->orderBy('created_at', 'desc')
                ->take(10)
                ->get();

            $tenancies = TenantManagement::where('assigned_agent_id', $agent->id)
                ->where('managed_by', business_owner_id())
                ->with(['tenantProfile', 'complex', 'residentialUnit', 'commercialUnit'])
                ->orderByDesc('created_at')
                ->get();

            $relatedComplexIds = Lead::where('assigned_agent_id', $agent->id)
                ->whereNotNull('complex_id')
                ->distinct()
                ->pluck('complex_id')
                ->merge($tenancies->pluck('complex_id'))
                ->filter()
                ->unique()
                ->values();

            $propertyOwnerId = auth()->user()->is_sub_account
                ? auth()->user()->main_account_user_id
                : business_owner_id();
            $properties = Complex::forBusiness($propertyOwnerId)
                ->where(function ($query) use ($agent, $relatedComplexIds) {
                    $query->where('assigned_agent_id', $agent->id);
                    if ($relatedComplexIds->isNotEmpty()) {
                        $query->orWhereIn('id', $relatedComplexIds);
                    }
                })
                ->orderBy('title')
                ->get(['id', 'title', 'slug', 'type', 'county']);

            // What this agent answers for: properties they manage as primary, and units delegated to them elsewhere.
            $responsibility = $this->responsibilityOf($agent);

            // Get agent's tasks (all of them for proper grouping)
            $tasks = LeadTask::where('assigned_agent_id', $agent->id)
                ->with(['lead', 'template', 'blockedByTask'])
                ->orderBy('phase')
                ->orderBy('sequence_order')
                ->orderBy('created_at', 'desc')
                ->get();
    
            // Activity timeline
            $activityTimeline = [];
            
            // Add lead assignments to timeline
            foreach ($leads->take(5) as $lead) {
                $activityTimeline[] = [
                    'date' => $lead->created_at,
                    'icon' => 'fa-user-plus',
                    'color' => 'primary',
                    'title' => 'Lead Assigned',
                    'description' => "Assigned lead: {$lead->full_name}"
                ];
            }
    
            // Add task completions to timeline
            $completedTasks = LeadTask::where('assigned_agent_id', $agent->id)
                ->where('status', 'completed')
                ->orderBy('completed_at', 'desc')
                ->take(5)
                ->get();
    
            foreach ($completedTasks as $task) {
                $activityTimeline[] = [
                    'date' => $task->completed_at,
                    'icon' => 'fa-check-circle',
                    'color' => 'success',
                    'title' => 'Task Completed',
                    'description' => $task->title
                ];
            }
    
            // Sort timeline by date
            usort($activityTimeline, function ($a, $b) {
                return $b['date'] <=> $a['date'];
            });
    
            // Sign-in link (team member) and commission for the chosen period.
            $login = $agent->user_id ? \App\Models\User::with('businessRole')->find($agent->user_id) : null;
            $canManageLogin = auth()->user()->hasBusinessPermission('agent_management', 'edit');
            $canInviteLogin = $canManageLogin && auth()->user()->hasBusinessPermission('subaccount_management', 'create');
            $teamRoles = $canInviteLogin ? BusinessRole::forBusiness(business_owner_id())->where('is_active', true)->orderBy('name')->get(['id', 'name']) : collect();
            [$period, $commission] = $this->commissionFor($agent, request());
            // Team: a lead's sub-agents with their shares and who is paid, or the lead a sub-agent works under.
            $agent->load(['reportsTo', 'subAgents']);
            $teams = app(\App\Services\Agents\AgentTeams::class);
            $team = $agent->has_team
                ? ['pays_to' => $teams->paysTo($agent->id, today()), 'splits' => $agent->subAgents->mapWithKeys(fn ($sub) => [$sub->id => $teams->splitFor($sub->id, today())])->all()]
                : ['pays_to' => $agent->reports_to_agent_id ? $teams->paysTo($agent->reports_to_agent_id, today()) : 'agents', 'split' => $agent->reports_to_agent_id ? $teams->splitFor($agent->id, today()) : null];
            $canEdit = auth()->user()->hasBusinessPermission('agent_management', 'edit');

            return view('pages.business.crm.agent_management.profile', compact(
                'agent',
                'statistics',
                'leads',
                'tenancies',
                'properties',
                'tasks',
                'performanceMetrics',
                'activityTimeline',
                'login',
                'canManageLogin',
                'canInviteLogin',
                'teamRoles',
                'period',
                'commission',
                'team',
                'canEdit',
                'responsibility'
            ));
    
        } catch (\Exception $e) {
            Log::error('Error loading agent profile', [
                'agent_id' => $id,
                'error' => $e->getMessage()
            ]);
    
            return redirect()->route('agent_management.index')
                ->with('error', 'Agent profile not found');
        }
    }

    /**
     * Properties the agent manages as primary manager, and the units delegated to them on other properties
     * (limited, like everything else, to what the viewer may see).
     *
     * @return array{primary: \Illuminate\Support\Collection, delegated: \Illuminate\Support\Collection, unit_count: int}
     */
    private function responsibilityOf(Agent $agent): array
    {
        $primary = Complex::where('assigned_agent_id', $agent->id)->where('management_type', Complex::MANAGED_BY_INDIVIDUAL)
            ->withCount(['complex_residential_units as residential_count', 'commercialUnits as commercial_count'])
            ->orderBy('title')->get(['id', 'title', 'slug', 'type', 'county', 'management_type', 'assigned_agent_id']);
        $units = collect()
            ->merge(\App\Models\ComplexResidentialUnit::where('assigned_agent_id', $agent->id)->get(['id', 'complex_id', 'unit_number'])->each(fn ($u) => $u->kind = 'residential'))
            ->merge(\App\Models\CommercialUnit::where('assigned_agent_id', $agent->id)->get(['id', 'complex_id', 'unit_number'])->each(fn ($u) => $u->kind = 'commercial'));
        $complexes = Complex::with('assignedAgent:id,first_name,last_name')->whereIn('id', $units->pluck('complex_id')->unique())
            ->whereNotIn('id', $primary->pluck('id'))->orderBy('title')->get(['id', 'title', 'slug', 'management_type', 'assigned_agent_id']);
        $delegated = $complexes->map(fn ($complex) => (object) [
            'complex' => $complex,
            'units' => $units->where('complex_id', $complex->id)->sortBy('unit_number', SORT_NATURAL)->values(),
        ]);
        return ['primary' => $primary, 'delegated' => $delegated, 'unit_count' => $delegated->sum(fn ($d) => $d->units->count())];
    }

    /** [period, commission] for the period chosen in the request (default: this month). */
    private function commissionFor(Agent $agent, Request $request): array
    {
        $period = \App\Services\Commission\AgentCommissionService::period($request->query('period'), $request->query('from'), $request->query('to'));
        $commission = app(\App\Services\Commission\AgentCommissionService::class)->forAgent($agent, $period['from'], $period['to']);
        return [$period, $commission];
    }

    /**
     * Update agent status
     */
    public function updateStatus(Request $request, $encryptedId)
    {
        try {
            $id = decrypt($encryptedId);
            $agent = Agent::where('id', $id)
                ->where('created_by', business_owner_id())
                ->firstOrFail();
    
            $agent->update([
                'status' => $request->status
            ]);
    
            return response()->json([
                'success' => true,
                'message' => 'Agent status updated successfully'
            ]);
    
        } catch (\Exception $e) {
            Log::error('Error updating agent status', [
                'agent_id' => $id,
                'error' => $e->getMessage()
            ]);
    
            return response()->json([
                'success' => false,
                'message' => 'Failed to update agent status'
            ], 500);
        }
    }

    /**
     * Show all tasks for a specific lead assigned to an agent
     */
    public function showLeadTasks($encryptedLeadId)
    {
        try {
            $leadId = decrypt($encryptedLeadId);
            $user = auth()->user();
            $lead = Lead::with(['assignedAgent', 'complex'])
                ->where('id', $leadId)
                ->whereHas('assignedAgent', fn ($query) => $query->where('created_by', $user->businessOwnerId()))
                ->firstOrFail();

            $agent = $lead->assignedAgent;
    
            // Get all tasks for this lead
            $tasks = LeadTask::with(['template', 'blockedByTask', 'creator', 'completedBy'])
                ->where('lead_id', $lead->id)
                ->where('assigned_agent_id', $agent->id)
                ->orderBy('phase')
                ->orderBy('sequence_order')
                ->orderBy('created_at')
                ->get();
    
            // Group tasks by phase
            $tasksByPhase = $tasks->groupBy('phase');
    
            // Calculate statistics using proper enum filtering
            $statistics = [
                'total_tasks' => $tasks->count(),
                'pending_tasks' => $tasks->filter(fn($task) => $task->status->value === 'pending')->count(),
                'in_progress_tasks' => $tasks->filter(fn($task) => $task->status->value === 'in_progress')->count(),
                'completed_tasks' => $tasks->filter(fn($task) => in_array($task->status->value, ['completed', 'skipped']))->count(),
                'blocked_tasks' => $tasks->filter(fn($task) => $task->status->value === 'blocked')->count(),
                'overdue_tasks' => $tasks->filter(function($task) {
                    return $task->isOverdue() && !in_array($task->status->value, ['completed', 'skipped', 'cancelled']);
                })->count()
            ];
    
            $progressPercentage = $statistics['total_tasks'] > 0 
                ? round(($statistics['completed_tasks'] / $statistics['total_tasks']) * 100) 
                : 0;
    
            return view('pages.business.crm.agent_management.lead_tasks', compact(
                'agent',
                'lead',
                'tasks',
                'tasksByPhase',
                'statistics',
                'progressPercentage'
            ));
    
        } catch (\Exception $e) {
            Log::error('Error loading lead tasks', [
                'lead_id' => $encryptedLeadId,
                'error' => $e->getMessage()
            ]);
    
            return redirect()->back()
                ->with('error', 'Failed to load lead tasks');
        }
    }
}
