<?php

namespace App\Http\Controllers\Api\BusinessFinder;

use App\Exceptions\BusinessAssignmentException;
use App\Http\Controllers\Controller;
use App\Http\Requests\BusinessFinder\AssignBusinessRequest;
use App\Http\Resources\BusinessLeadResource;
use App\Http\Resources\LeadResource;
use App\Models\BusinessLead;
use App\Services\BusinessFinder\BusinessAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'BusinessAssignInput', required: ['assign_to'], properties: [
    new OA\Property(property: 'assign_to', type: 'integer', nullable: true, example: 7, description: 'Salesperson (from GET /api/business-finder/assignees). null = take the assignment back (only before the business is saved to the CRM)'),
    new OA\Property(property: 'save_to_crm', type: 'boolean', default: false, description: 'Also save it to the CRM now: the lead (and first call) go to assign_to. Ignored when the business is already in the CRM'),
    new OA\Property(property: 'priority', type: 'string', nullable: true, enum: ['High', 'Medium', 'Low'], description: 'With save_to_crm'),
    new OA\Property(property: 'lead_status', type: 'string', nullable: true, enum: ['New', 'Interested', 'Follow-up', 'Won', 'Lost']),
    new OA\Property(property: 'next_followup_date', type: 'string', format: 'date', nullable: true, example: '2026-12-05', description: 'With save_to_crm: first call (skipped for "Do not contact" businesses)'),
    new OA\Property(property: 'next_followup_time', type: 'string', nullable: true, example: '11:00'),
    new OA\Property(property: 'on_duplicate', type: 'string', nullable: true, enum: ['reject', 'link'], description: 'With save_to_crm: when the salesperson already has a lead with this phone'),
])]
class BusinessAssignmentController extends Controller
{
    public function __construct(private readonly BusinessAssignmentService $assignments) {}

    #[OA\Get(
        path: '/api/business-finder/assignees', summary: 'Salespeople a manager/admin can assign businesses to',
        description: 'Active CRM users (no researchers): the manager and their team; admins: everyone. 403 for sales and researcher accounts.',
        tags: ['Business Finder assignment'], security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'data', type: 'array', items: new OA\Items(properties: [
                    new OA\Property(property: 'id', type: 'integer', example: 7),
                    new OA\Property(property: 'name', type: 'string', example: 'Priya'),
                    new OA\Property(property: 'role', type: 'string', example: 'sales'),
                ])),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthenticated'),
            new OA\Response(response: 403, description: 'Not a manager or admin'),
        ]
    )]
    public function assignees(Request $request): JsonResponse
    {
        abort_unless($this->assignments->canAssign($request->user()), 403, 'Only managers and admins can assign businesses.');

        return response()->json(['data' => $this->assignments->assignees($request->user())
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role?->value])->values()]);
    }

    #[OA\Post(
        path: '/api/business-finder/leads/{id}/assign', summary: 'Assign a business to a salesperson (or move its CRM lead)',
        description: "Managers and admins only. The business stays credited to whoever found it.\n\n"
            ."| Business | What happens |\n|---|---|\n"
            ."| Not in the CRM | Assigned: the salesperson sees it in their list (`assigned_to=me`) and saves it to the CRM when ready. `assign_to: null` takes it back |\n"
            ."| Not in the CRM + `save_to_crm: true` | CRM lead (and optional first call) created for the salesperson |\n"
            ."| Already in the CRM | The lead and its follow-ups move to the salesperson |\n\n"
            .'`result` is one of `assigned`, `unassigned`, `saved_to_crm`, `lead_moved`, `unchanged`.',
        tags: ['Business Finder assignment'], security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BusinessAssignInput')),
        responses: [
            new OA\Response(response: 200, description: 'Done', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'result', type: 'string', example: 'assigned'),
                new OA\Property(property: 'data', ref: '#/components/schemas/BusinessLead'),
                new OA\Property(property: 'lead', ref: '#/components/schemas/Lead', nullable: true),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthenticated'),
            new OA\Response(response: 403, description: 'Not a manager/admin, or that user is outside your team / a researcher'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'The salesperson already has a lead with this phone (use on_duplicate=link)'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function assign(AssignBusinessRequest $request, BusinessLead $businessLead): JsonResponse
    {
        $actor = $request->user();
        abort_unless($this->assignments->canAssign($actor), 403, 'Only managers and admins can assign businesses.');
        $to = $this->resolveAssignee($request);

        try {
            $result = $this->assignments->assign($actor, $businessLead, $to, $request->options());
        } catch (BusinessAssignmentException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
        $business = $businessLead->refresh()->load(['lead.user:id,name', 'user:id,name', 'assignee:id,name']);

        return response()->json([
            'result' => $result,
            'data' => new BusinessLeadResource($business),
            'lead' => $business->lead ? new LeadResource($business->lead) : null,
        ]);
    }

    #[OA\Post(
        path: '/api/business-finder/leads/bulk-assign', summary: 'Assign many businesses to one salesperson',
        description: 'Same rules as /assign, for up to 200 businesses (`ids`). Each business succeeds or fails on its own; failures (e.g. a duplicate phone) are listed with a message.',
        tags: ['Business Finder assignment'], security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(allOf: [
            new OA\Schema(required: ['ids'], properties: [new OA\Property(property: 'ids', type: 'array', items: new OA\Items(type: 'integer'), example: [12, 15, 18])]),
            new OA\Schema(ref: '#/components/schemas/BusinessAssignInput'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Summary and per-business results', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'summary', type: 'object', example: ['assigned' => 2, 'unassigned' => 0, 'saved_to_crm' => 0, 'lead_moved' => 0, 'unchanged' => 0, 'failed' => 1]),
                new OA\Property(property: 'results', type: 'array', items: new OA\Items(properties: [
                    new OA\Property(property: 'id', type: 'integer'),
                    new OA\Property(property: 'business_name', type: 'string', nullable: true),
                    new OA\Property(property: 'result', type: 'string', example: 'failed'),
                    new OA\Property(property: 'message', type: 'string', nullable: true, example: 'Priya: A CRM lead with this phone number already exists.'),
                ])),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthenticated'),
            new OA\Response(response: 403, description: 'Not a manager/admin, or that user is outside your team / a researcher'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function bulkAssign(AssignBusinessRequest $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($this->assignments->canAssign($actor), 403, 'Only managers and admins can assign businesses.');
        $to = $this->resolveAssignee($request);

        return response()->json($this->assignments->bulk($actor, $request->ids(), $to, $request->options()));
    }

    private function resolveAssignee(AssignBusinessRequest $request): ?\App\Models\User
    {
        $id = $request->assignToId();
        if ($id === null) {
            return null;
        }
        $to = $this->assignments->findAssignee($request->user(), $id);
        abort_if($to === null, 403, 'You cannot assign work to that user (outside your team, inactive or a researcher).');

        return $to;
    }
}
