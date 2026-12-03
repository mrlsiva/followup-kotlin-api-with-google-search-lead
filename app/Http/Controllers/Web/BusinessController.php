<?php

namespace App\Http\Controllers\Web;

use App\Support\Categories;
use App\Enums\ContactStatus;
use App\Enums\WebsiteStatus;
use App\Exceptions\BusinessAssignmentException;
use App\Exceptions\DuplicateBusinessException;
use App\Http\Requests\BusinessFinder\AssignBusinessRequest;
use App\Http\Requests\BusinessFinder\BusinessLeadRequest;
use App\Http\Requests\BusinessFinder\ConvertBusinessLeadRequest;
use App\Http\Requests\BusinessFinder\VerifyContactRequest;
use App\Http\Requests\BusinessFinder\VerifyWebsiteRequest;
use App\Models\AuditLog;
use App\Enums\UserRole;
use App\Models\BusinessLead;
use App\Models\User;
use Illuminate\Support\Collection;
use App\Services\BusinessFinder\BusinessAssignmentService;
use App\Services\BusinessFinder\BusinessLeadExporter;
use App\Services\BusinessFinder\BusinessLeadQuery;
use App\Services\BusinessFinder\BusinessLeadService;
use App\Services\BusinessFinder\WebsiteChecker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Researched businesses: list, add to CRM, edit, verify, convert, export. */
class BusinessController extends WebController
{
    public function __construct(
        private readonly BusinessLeadService $service,
        private readonly BusinessAssignmentService $assignments,
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate(BusinessLeadQuery::rules());
        $base = BusinessLeadQuery::baseFor($request->user(), $request->input('owner') ?: 'team');

        return view('businesses.index', [
            'businesses' => BusinessLeadQuery::build($request->user(), $filters, $base)->with(['lead', 'user:id,name', 'assignee:id,name'])
                ->paginate(20)->withQueryString(),
            'users' => $this->teamUsers($request->user()),
            'assignees' => $this->assignments->canAssign($request->user()) ? $this->assignments->assignees($request->user()) : collect(),
        ]);
    }

    public function create(Request $request): View
    {
        $search = $request->filled('search_id') ? $request->user()->businessSearches()->find($request->integer('search_id')) : null;

        return view('businesses.form', [
            'business' => new BusinessLead([
                'category' => $search?->category && in_array($search->category, Categories::assignable(), true) ? $search->category : Categories::OTHER,
                'city' => $search?->city,
                'district' => $search?->district,
                'area' => $search?->area,
                'pincode' => $search?->pincode,
                'website_status' => WebsiteStatus::Pending,
                'contact_status' => ContactStatus::Pending,
            ]),
            'search' => $search,
        ]);
    }

    public function store(BusinessLeadRequest $request): RedirectResponse
    {
        try {
            $business = $this->service->create($request->user(), $request->businessData(), $request->crmOptions());
        } catch (DuplicateBusinessException $e) {
            return back()->withInput()->with('duplicate', [
                'message' => $e->getMessage(),
                'lead' => $e->lead ? ['name' => $e->lead->name, 'company' => $e->lead->company, 'url' => route('leads.show', $e->lead)] : null,
                'business' => $e->businessLead ? ['name' => $e->businessLead->business_name, 'url' => route('businesses.show', $e->businessLead)] : null,
                'can_link' => $e->businessLead === null,
            ]);
        }

        return redirect()->route('businesses.show', $business)
            ->with('success', $business->lead ? __('Business saved to CRM as a new lead.') : __('Business saved.'));
    }

    public function show(Request $request, BusinessLead $businessLead): View
    {
        $businessLead->load(['user:id,name', 'search', 'lead.followups' => fn ($q) => $q
            ->orderByRaw("status = 'pending' DESC")
            ->orderByRaw('COALESCE(completed_at, scheduled_at) DESC')]);

        $businessLead->loadMissing(['assignee:id,name', 'lead.user:id,name']);
        $user = $request->user();
        $canEdit = $businessLead->canBeEditedBy($user);
        $canConvert = $canEdit && $user->canUseCrm();
        $canAssign = $canEdit && $this->assignments->canAssign($user);

        return view('businesses.show', [
            'b' => $businessLead,
            'isOwner' => $businessLead->user_id === $user->id,
            'canEdit' => $canEdit,
            'canDelete' => $businessLead->canBeDeletedBy($user),
            'canUseCrm' => $user->canUseCrm(),
            'canConvert' => $canConvert,
            'canAssign' => $canAssign,
            // Who the new CRM lead can belong to (people who do CRM work: never researchers)
            'assignees' => $canConvert || $canAssign ? $this->assignments->assignees($user) : collect(),
            'defaultAssignee' => $this->service->defaultLeadOwner($businessLead, $user)->id,
        ]);
    }

    public function edit(BusinessLead $businessLead): View
    {
        $this->ensureCanEditBusiness($businessLead);

        return view('businesses.form', ['business' => $businessLead, 'search' => null]);
    }

    public function update(BusinessLeadRequest $request, BusinessLead $businessLead): RedirectResponse
    {
        $this->ensureCanEditBusiness($businessLead);
        try {
            $this->service->update($businessLead, $request->businessData());
        } catch (DuplicateBusinessException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('businesses.show', $businessLead)->with('success', __('Business updated.'));
    }

    public function destroy(BusinessLead $businessLead): RedirectResponse
    {
        abort_unless($businessLead->canBeDeletedBy(auth()->user()), 403, __('You cannot change this record.'));
        $businessLead->delete();
        AuditLog::record('business_lead.deleted', $businessLead, ['business_name' => $businessLead->business_name]);

        return redirect()->route('businesses.index')->with('success', __('Business removed. The CRM lead (if any) is kept.'));
    }

    public function convert(ConvertBusinessLeadRequest $request, BusinessLead $businessLead): RedirectResponse
    {
        $this->ensureCanEditBusiness($businessLead);
        $user = $request->user();
        abort_unless($user->canUseCrm(), 403);
        if ($businessLead->isSavedToCrm()) {
            return back()->with('error', __('This business is already saved to the CRM.'));
        }

        // Lead owner: the chosen salesperson, else the assignee, else the finder (if they do CRM work), else the current user.
        $owner = $request->filled('assign_to')
            ? $this->assignments->findAssignee($user, $request->integer('assign_to'))
            : $this->service->defaultLeadOwner($businessLead, $user);
        abort_if($owner === null, 403, __('You cannot assign this lead to that user.'));

        try {
            $this->service->convert($businessLead, $request->options(), $owner);
        } catch (DuplicateBusinessException $e) {
            return back()->with('duplicate', [
                'message' => $e->getMessage(),
                'lead' => $e->lead ? ['name' => $e->lead->name, 'company' => $e->lead->company, 'url' => route('leads.show', $e->lead)] : null,
                'business' => null,
                'can_link' => true,
            ]);
        }

        return back()->with('success', __('Business saved to CRM as a new lead.'));
    }

    /** Manager/admin: assign one business to a salesperson, save it to the CRM for them, or move its lead. */
    public function assign(AssignBusinessRequest $request, BusinessLead $businessLead): RedirectResponse
    {
        $user = $request->user();
        $to = $this->assigneeOrAbort($request);
        try {
            $result = $this->assignments->assign($user, $businessLead, $to, $request->options());
        } catch (BusinessAssignmentException $e) {
            abort_if($e->status === 403, 403, $e->getMessage());

            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', match ($result) {
            BusinessAssignmentService::ASSIGNED => __('Business assigned to :name.', ['name' => $to->name]),
            BusinessAssignmentService::UNASSIGNED => __('Assignment removed.'),
            BusinessAssignmentService::SAVED => __('Saved to CRM for :name.', ['name' => $to->name]),
            BusinessAssignmentService::MOVED => __('Lead moved to :name.', ['name' => $to->name]),
            default => __('Nothing to change.'),
        });
    }

    /** Manager/admin: assign the ticked businesses (and optionally save them to the CRM) in one go. */
    public function bulkAssign(AssignBusinessRequest $request): RedirectResponse
    {
        $to = $this->assigneeOrAbort($request);
        $out = $this->assignments->bulk($request->user(), $request->ids(), $to, $request->options());
        $s = $out['summary'];
        $done = $s[BusinessAssignmentService::ASSIGNED] + $s[BusinessAssignmentService::UNASSIGNED]
            + $s[BusinessAssignmentService::SAVED] + $s[BusinessAssignmentService::MOVED];

        $message = __(':done of :total businesses updated (:saved saved to CRM, :moved leads moved).', [
            'done' => $done, 'total' => count($out['results']),
            'saved' => $s[BusinessAssignmentService::SAVED], 'moved' => $s[BusinessAssignmentService::MOVED],
        ]);
        $failed = collect($out['results'])->where('result', BusinessAssignmentService::FAILED)
            ->map(fn ($r) => ($r['business_name'] ?? '#'.$r['id']).': '.$r['message'])->values()->all();

        return back()->with($failed ? 'error' : 'success', $failed ? $message.' '.__('Not done').': '.implode(' · ', $failed) : $message);
    }

    private function assigneeOrAbort(AssignBusinessRequest $request): ?User
    {
        $user = $request->user();
        abort_unless($this->assignments->canAssign($user), 403, __('Only managers and admins can assign businesses.'));
        $id = $request->assignToId();
        if ($id === null) {
            return null;
        }
        $to = $this->assignments->findAssignee($user, $id);
        abort_if($to === null, 403, __('You cannot assign this lead to that user.'));

        return $to;
    }

    /** The finder, the assignee, or their manager / an admin. */
    private function ensureCanEditBusiness(BusinessLead $business): void
    {
        abort_unless($business->canBeEditedBy(auth()->user()), 403, __('You cannot change this record.'));
    }

    public function verifyContact(VerifyContactRequest $request, BusinessLead $businessLead): RedirectResponse
    {
        $this->ensureCanEditBusiness($businessLead);
        try {
            $this->service->verifyContact($businessLead, $request->validated());
        } catch (DuplicateBusinessException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Contact verification saved.'));
    }

    /** AJAX: check and store the website result. */
    public function verifyWebsite(VerifyWebsiteRequest $request, BusinessLead $businessLead, WebsiteChecker $checker): JsonResponse
    {
        $this->ensureCanEditBusiness($businessLead);
        $result = $checker->check($request->input('url') ?: $businessLead->website_url);
        if (in_array($result['result'], [WebsiteChecker::INVALID_URL, WebsiteChecker::NOT_ALLOWED], true)) {
            return response()->json(['message' => $result['message'], 'check' => $result], 422);
        }
        $b = $this->service->applyWebsiteCheck($businessLead, $result, $request->filled('url') ? $result['url'] : null);

        return response()->json([
            'check' => $result,
            'business' => [
                'website_url' => $b->website_url,
                'website_status' => $b->website_status->value,
                'website_status_label' => __($b->website_status->value),
                'website_checked_at' => $b->website_checked_at?->format('d M Y, h:i A'),
                'website_http_status' => $b->website_http_status,
            ],
        ]);
    }

    public function export(Request $request, string $format, BusinessLeadExporter $exporter): BinaryFileResponse|RedirectResponse
    {
        $spec = ['csv' => ['csv', 'text/csv'], 'excel' => ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], 'pdf' => ['pdf', 'application/pdf']][$format];
        $filters = $request->validate(BusinessLeadQuery::rules());
        $base = BusinessLeadQuery::baseFor($request->user(), $request->input('owner') ?: 'team');
        try {
            $result = $exporter->export($request->user(), $filters, $spec[0], $base);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        AuditLog::record('business_lead.exported', null, ['format' => $format, 'count' => $result['count'], 'filters' => $filters]);

        return response()->download($result['path'], 'business_leads_'.now()->format('Ymd_His').'.'.$spec[0], ['Content-Type' => $spec[1]])->deleteFileAfterSend();
    }
}
