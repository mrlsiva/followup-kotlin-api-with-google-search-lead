<?php

namespace App\Services\BusinessFinder;

use App\Enums\UserRole;
use App\Exceptions\BusinessAssignmentException;
use App\Exceptions\DuplicateBusinessException;
use App\Models\AuditLog;
use App\Models\BusinessLead;
use App\Models\User;
use App\Services\LeadOwnershipService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Managers and admins hand researched businesses to salespeople.
 *
 * - Not in the CRM yet: assign (the salesperson reviews it and saves it to the CRM when ready), or
 *   assign and save to the CRM at once (the lead and its first call go to the salesperson).
 * - Already in the CRM: the lead (with its follow-ups) moves to the new salesperson.
 *
 * The business stays credited to whoever found it (user_id).
 */
class BusinessAssignmentService
{
    public const ASSIGNED = 'assigned';
    public const UNASSIGNED = 'unassigned';
    public const SAVED = 'saved_to_crm';
    public const MOVED = 'lead_moved';
    public const UNCHANGED = 'unchanged';
    public const FAILED = 'failed';

    public function __construct(
        private readonly BusinessLeadService $businesses,
        private readonly LeadOwnershipService $ownership,
    ) {}

    public function canAssign(User $actor): bool
    {
        return $actor->canViewTeam();
    }

    /** Active CRM users (never researchers) this person may hand work to: themselves and their team (admins: all). */
    public function assignees(User $actor): Collection
    {
        return $actor->visibleUsers()->active()
            ->where('role', '!=', UserRole::Researcher->value)
            ->get(['id', 'name', 'role']);
    }

    /** The user with this id, if $actor may assign to them. */
    public function findAssignee(User $actor, ?int $userId): ?User
    {
        return $userId !== null && $this->assignees($actor)->contains('id', $userId) ? User::find($userId) : null;
    }

    /**
     * @param  array{save_to_crm?: bool, on_duplicate?: string, priority?: ?string, status?: ?string, next_at?: mixed}  $options
     * @return string one of the result constants
     *
     * @throws BusinessAssignmentException
     */
    public function assign(User $actor, BusinessLead $business, ?User $to, array $options = []): string
    {
        if (! $this->canAssign($actor)) {
            throw new BusinessAssignmentException('Only managers and admins can assign businesses.', 403);
        }
        if (! $business->canBeEditedBy($actor)) {
            throw new BusinessAssignmentException('You cannot change this business.', 403);
        }
        if ($to && ! $this->findAssignee($actor, $to->id)) {
            throw new BusinessAssignmentException('You cannot assign work to that user.', 403);
        }

        $business->loadMissing('lead');
        if ($business->isSavedToCrm()) {
            return $this->moveLead($actor, $business, $to);
        }

        if (! empty($options['save_to_crm'])) {
            if (! $to) {
                throw new BusinessAssignmentException('Pick the salesperson who gets the CRM lead.', 422);
            }
            try {
                $this->businesses->convert($business, $options, $to);
            } catch (DuplicateBusinessException $e) {
                throw new BusinessAssignmentException($to->name.': '.$e->getMessage());
            }

            return self::SAVED;
        }

        if ($business->assigned_to === $to?->id) {
            return self::UNCHANGED;
        }
        $from = $business->assigned_to;
        $business->forceFill(['assigned_to' => $to?->id, 'assigned_at' => $to ? now() : null])->save();
        AuditLog::record($to ? 'business_lead.assigned' : 'business_lead.unassigned', $business, [
            'from_user_id' => $from, 'to_user_id' => $to?->id,
        ]);

        return $to ? self::ASSIGNED : self::UNASSIGNED;
    }

    /**
     * Assign many businesses (only those the actor can see). Each one succeeds or fails on its own.
     *
     * @param  list<int>  $ids
     * @return array{summary: array<string, int>, results: list<array{id: int, business_name: ?string, result: string, message: ?string}>}
     */
    public function bulk(User $actor, array $ids, ?User $to, array $options = []): array
    {
        $found = BusinessLead::query()->visibleTo($actor)->whereKey($ids)->with(['lead', 'assignee', 'user'])->get()->keyBy('id');
        $results = [];
        foreach (array_values(array_unique($ids)) as $id) {
            $business = $found->get($id);
            if (! $business) {
                $results[] = ['id' => (int) $id, 'business_name' => null, 'result' => self::FAILED, 'message' => 'Not found.'];

                continue;
            }
            try {
                $result = DB::transaction(fn () => $this->assign($actor, $business, $to, $options));
                $results[] = ['id' => $business->id, 'business_name' => $business->business_name, 'result' => $result, 'message' => null];
            } catch (BusinessAssignmentException $e) {
                $results[] = ['id' => $business->id, 'business_name' => $business->business_name, 'result' => self::FAILED, 'message' => $e->getMessage()];
            }
        }

        $summary = array_fill_keys([self::ASSIGNED, self::UNASSIGNED, self::SAVED, self::MOVED, self::UNCHANGED, self::FAILED], 0);
        foreach ($results as $r) {
            $summary[$r['result']]++;
        }

        return ['summary' => $summary, 'results' => $results];
    }

    private function moveLead(User $actor, BusinessLead $business, ?User $to): string
    {
        $lead = $business->lead;
        if (! $to) {
            throw new BusinessAssignmentException('This business is already in the CRM. Pick the salesperson to move the lead to.', 422);
        }
        if ((int) $lead->user_id === $to->id) {
            return self::UNCHANGED;
        }
        if (! $actor->canReassign((int) $lead->user_id)) {
            throw new BusinessAssignmentException('You cannot move this lead.', 403);
        }
        try {
            $this->ownership->reassign($lead, $to);
        } catch (RuntimeException $e) {
            throw new BusinessAssignmentException($e->getMessage());
        }

        return self::MOVED;
    }
}
