<?php

namespace App\Services;

use App\Exceptions\WorkflowTransitionException;
use App\Models\Approval;
use App\Models\Request;
use App\Models\RequestStageLog;
use App\Models\RequestStatus;
use App\Models\RequestStatusHistory;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkflowStage;
use App\Models\WorkflowTransition;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Executes the transition map stored in workflow_transitions.
 *
 * This service is the single write boundary for moving an existing
 * request. The database row is locked before the rule is resolved so two
 * actors cannot both advance the same stage and leave contradictory histories.
 */
class WorkflowService
{
    // Stage 23 — every path that moves a request comes through this
    // service, so notifying from here means the detail screen, the approval
    // queues and the committee decision all announce a move exactly once.
    // Stage 70 — the numbering generator is a dependency of this service, not
    // of a controller, because the قيد hop (requirements_check -> approve) is
    // reachable from two endpoints: RequestController::transition() and
    // ApprovalController::store(). Allocating from either one alone would
    // leave the other minting no number at all.
    public function __construct(
        private readonly NotificationDispatcher $notifications,
        private readonly ArtifactNumberGenerator $numbers,
        private readonly CommitteeStatusService $committeeStatus,
    ) {}

    /**
     * Workflow stage code => immutable business approval level.
     *
     * Stage order remains useful for routing, while this level gives reports
     * a stable reviewer-to-final sequence even if stage labels later change.
     */
    // Stage 57 removed competent_authority as a distinct approval tier — the
    // standard has no third post-committee approver, only the mayor and, when
    // required, the ministry (see AGENT_NOTES.md). A full chain is now 5
    // levels, not 6.
    /**
     * High open items (2026-11-13) — actions the engine no longer takes. The
     * seeder deletes R08's `deadline_expired` from Standard v1 only, so a
     * version copied before then keeps the rows; refusing the action by name
     * means no such row can be offered, applied, or grant sight of a file.
     */
    public const REMOVED_ACTIONS = ['deadline_expired'];

    private const APPROVAL_LEVELS = [
        'requirements_check' => 1,
        'receive_from_committee' => 2,
        'approval_by_authority' => 3,
        'local_governance_ministry' => 4,
        'final_approval_archiving' => 5,
    ];

    /**
     * Stage 64, Track J — stages `reopenAtStage()` refuses as a target,
     * whether the caller is Stage 64's `appeal_redo` outcome or Stage 66's
     * general reopen mechanism (both share this exclusion — see
     * reopenAtStage()'s own docblock). The three front-of-chain intake/
     * routing stages involve no decision-making a legal review could find
     * defective; the fourth, `receive_and_register`, has a real mechanical
     * gap — its only outbound actions are the three `register` rows gated by
     * `required_status_id` on one of the three `routed_to_*` statuses, which
     * neither `reopened_by_appeal` nor `reopened_for_representation` would
     * ever satisfy, stranding the request.
     */
    private const REDO_EXCLUDED_STAGE_CODES = [
        'receive_from_municipality', 'direct_manager_review', 'administrative_routing', 'receive_and_register',
        // Stage 102 — off the path: nothing leaves them, so a file reopened
        // there would be stranded.
        'reviewer_review', 'observations', 'forward_to_committee',
    ];

    /**
     * These statuses have left the stage-changing workflow even when the last
     * stage still has configured rules. `in_execution` is deliberately here:
     * Stage 37's status-only output service owns its eventual close.
     * `decision_withdrawn`/`decision_amended` (Stage 64, Track J) are here
     * too: once an appeal has finally overturned or amended a decision, the
     * appeal body's own resolution is the final word — no further ordinary
     * workflow move follows. Public because the workflow designer's validator
     * (slice 3) asks the same question of a draft: can a file end?
     */
    public const TERMINAL_STATUS_CODES = ['cancelled', 'archived', 'not_approved', 'in_execution', 'executed', 'completed_closed', 'decision_withdrawn', 'decision_amended'];

    /**
     * Actions this actor may currently attempt, for rendering the workspace.
     *
     * The transition method repeats every check under a row lock; this is only
     * an ergonomic preview and must never be treated as authorization by itself.
     *
     * @return Collection<int, string>
     */
    public function availableActions(Request $requestRecord, User $actor): Collection
    {
        return $this->availableTransitions($requestRecord, $actor)
            ->pluck('action')
            ->values();
    }

    /**
     * Full rule metadata for rendering normal and exception actions distinctly.
     *
     * @return Collection<int, WorkflowTransition>
     */
    // Stage 16 — expose exception/comment metadata without weakening execution checks.
    public function availableTransitions(Request $requestRecord, User $actor): Collection
    {
        if (! $requestRecord->exists
            || ! $actor->exists
            || ! $actor->is_active
            || $requestRecord->current_stage_id === null
            || $this->hasTerminalStatus($requestRecord)) {
            return collect();
        }

        $roleIds = $this->actorRoleIds($requestRecord, $actor);

        return WorkflowTransition::query()
            ->where('from_stage_id', $requestRecord->current_stage_id)
            ->whereNotIn('action', self::REMOVED_ACTIONS)
            ->where(function ($query) use ($requestRecord) {
                $query->whereNull('request_type_id');

                if ($requestRecord->request_type_id !== null) {
                    $query->orWhere('request_type_id', $requestRecord->request_type_id);
                }
            })
            ->orderByRaw('order_no is null')
            ->orderBy('order_no')
            ->orderBy('id')
            ->get()
            ->groupBy('action')
            ->map(function (Collection $rules) use ($roleIds, $actor, $requestRecord) {
                $specific = $rules->whereNotNull('request_type_id');
                $applicable = $specific->isNotEmpty() ? $specific : $rules->whereNull('request_type_id');
                $allowed = $applicable
                    ->filter(fn (WorkflowTransition $rule) => $this->actorMayUse($rule, $requestRecord, $actor, $roleIds))
                    ->values();

                // An ambiguous rule is not genuinely available: execution
                // would fail closed, so the preview must not invite the click.
                return $this->pickRule($allowed);
            })
            ->filter()
            ->sortBy(fn (WorkflowTransition $rule) => [$rule->order_no === null, $rule->order_no, $rule->id])
            ->values();
    }

    /**
     * Move a request through one configured workflow transition.
     *
     * The optional comment is unused by the Stage 14 happy path, but belongs at
     * this boundary because Stage 16 exception rules can require it. Approving
     * is a plain confirmation — signatures have been removed from the system.
     *
     * @throws WorkflowTransitionException
     */
    // Stage 14 — atomic, role-aware workflow state transitions.
    public function transition(
        Request $requestRecord,
        string $action,
        User $actor,
        ?string $comment = null,
    ): Request {
        if (! $requestRecord->exists) {
            throw WorkflowTransitionException::requestNotPersisted();
        }

        if (! $actor->exists || ! $actor->is_active) {
            throw WorkflowTransitionException::actorNotActive();
        }

        $action = trim($action);
        $comment = filled($comment) ? trim($comment) : null;

        if ($action === '') {
            throw WorkflowTransitionException::actionRequired();
        }

        // Screen permissions decide who may approve at a level; this separate
        // conflict-of-interest rule still applies when one person holds both
        // the submitter and approver roles.
        //
        // Stage 95 — and when the actor is صاحب العلاقة rather than the
        // filer. Appendix 19's rule names مقدم الطلب, but an employee
        // approving the matter their own file is ABOUT is the worse of the
        // two cases, so both are refused.
        if ($action === 'approve' && $this->actorIsAnInterestedParty($requestRecord, $actor)) {
            throw WorkflowTransitionException::cannotApproveOwnRequest();
        }

        // Workflow designer — slice 4. actorMayUse() would refuse it too, but as
        // "no role"; say why instead. Re-checked under the lock by actorMayUse().
        if ($this->actorIsAnInterestedParty($requestRecord, $actor)
            && $this->transitionCandidates($requestRecord, $action)->contains('requires_checks', true)) {
            throw WorkflowTransitionException::cannotCompleteOwnStep();
        }

        // Read before the transaction so the قيد can be detected after it:
        // grantReferenceNumberIfRegistering() is one-way and idempotent (null
        // -> value, never value -> a different value), so this comparison is
        // true exactly once in a request's life, whichever hop happens to mint
        // it. Detecting the allocation rather than hardcoding the stage keeps
        // it true wherever the seeded map puts the قيد.
        $referenceBeforeMove = $requestRecord->reference_number;

        [$movedRequest, $fromStage, $toStage] = DB::transaction(function () use ($requestRecord, $action, $actor, $comment) {
            $lockedRequest = Request::query()
                ->lockForUpdate()
                ->findOrFail($requestRecord->getKey());

            if ($lockedRequest->current_stage_id === null) {
                throw WorkflowTransitionException::currentStageRequired();
            }

            if ($this->hasTerminalStatus($lockedRequest)) {
                throw WorkflowTransitionException::requestClosed();
            }

            $candidates = $this->transitionCandidates($lockedRequest, $action);

            if ($candidates->isEmpty()) {
                throw WorkflowTransitionException::transitionNotConfigured();
            }

            $roleIds = $this->actorRoleIds($lockedRequest, $actor);
            $allowed = $candidates
                ->filter(fn (WorkflowTransition $rule) => $this->actorMayUse($rule, $lockedRequest, $actor, $roleIds))
                ->values();

            if ($allowed->isEmpty()) {
                throw WorkflowTransitionException::roleNotAllowed();
            }

            // Multiple matches make the destination depend on row order. Fail
            // closed so a configuration mistake cannot move work unpredictably.
            $rule = $this->pickRule($allowed);

            if ($rule === null) {
                throw WorkflowTransitionException::ambiguousConfiguration();
            }

            return $this->sendToLegalReviewAtTheQaid($this->skipManagerReviewForDean(
                $this->applyRule($lockedRequest, $rule, $action, $actor, $comment),
                $actor,
            ), $actor);
        });

        // Outside the request: the notifications describe a move that has
        // already happened. The dispatcher queues them after-commit as well
        // (see its send()), so a caller that wraps this in a request of
        // its own — DecisionController does — still can't announce a decision
        // that later rolls back.
        $this->notifications->stageChanged($movedRequest, $actor, $action, $fromStage, $toStage);

        // The submitter holds a PM-RCV receipt until this moment and would
        // otherwise never learn that the number they were given has been
        // superseded — every later notice quotes the PM-COM one. Deliberately
        // its own event rather than folded into Art. 101's moment 1, which
        // also fires here and keeps [D]'s own wording; see AGENT_NOTES.md for
        // why both are sent and must not be collapsed into one.
        if ($referenceBeforeMove === null && $movedRequest->reference_number !== null) {
            $this->notifications->referenceAssigned($movedRequest, $actor);
        }

        return $movedRequest;
    }

    /**
     * Perform a system-initiated hop through ONE already-resolved rule, with
     * NO actor/role/manager check — for hand-offs the code itself decides on,
     * not a human choosing among available actions.
     *
     * Diagram-alignment redesign: `RequestController::store()` uses this
     * to move a freshly created request straight from intake into
     * `direct_manager_review`. Intake itself may be performed by any of
     * R01-R06 (see ScreenRolePermissionSeeder's `request_intake` grant),
     * but the seeded `submit` row is R01-gated — routing that hop through
     * transition()'s normal actor check would 403 an R02+ clerk filing on
     * someone else's behalf, even though the hop is not that clerk's action
     * at all. Resolving the canonical (non-exception) rule directly and
     * skipping actorMayUse() entirely is what makes this safe: the caller,
     * not a role check, is vouching that this specific hop should happen.
     *
     * Must be called from within an existing DB transaction. It does not open
     * its own and does not lock the row — the caller just created the
     * request in that same transaction, so nothing else can be racing it.
     *
     * @throws WorkflowTransitionException
     */
    public function applySystemTransition(
        Request $requestRecord,
        string $fromStageCode,
        string $action,
        User $actor,
        ?string $comment = null,
    ): Request {
        [$movedRequest, $fromStageModel, $toStageModel] = $this->skipManagerReviewForDean(
            $this->applyRule($requestRecord, $this->systemRule($requestRecord, $fromStageCode, $action), $action, $actor, $comment),
            $actor,
        );

        $this->notifications->stageChanged($movedRequest, $actor, $action, $fromStageModel, $toStageModel);

        return $movedRequest;
    }

    /**
     * The paper sitting (user decision 2026-10-18): the مقرر enters, after the
     * fact, the توصية the committee reached on paper, and the file takes the
     * committee stage's own seeded row for it (`approve`, `reject_by_committee`
     * or `defer`). Those rows name the chair, who no longer records anything,
     * so the caller vouches for the actor — MeetingDuties::recordResultsRefusal()
     * has already checked they are this meeting's مقرر. The row and the file's
     * position are still checked, under the caller's lock.
     *
     * Must run inside the caller's transaction, on a row it locked.
     *
     * @throws WorkflowTransitionException
     */
    public function applyCommitteeRecommendation(Request $lockedRequest, string $action, User $actor, ?string $comment): Request
    {
        if ($lockedRequest->currentStage()->value('code') !== 'receive_from_committee' || $this->hasTerminalStatus($lockedRequest)) {
            throw WorkflowTransitionException::transitionNotConfigured();
        }

        $rule = $this->pickRule($this->transitionCandidates($lockedRequest, $action));
        if ($rule === null) {
            throw WorkflowTransitionException::ambiguousConfiguration();
        }

        [$movedRequest, $fromStage, $toStage] = $this->applyRule($lockedRequest, $rule, $action, $actor, filled($comment) ? trim($comment) : null);

        $this->notifications->stageChanged($movedRequest, $actor, $action, $fromStage, $toStage);

        return $movedRequest;
    }

    /**
     * العميد has no direct manager to approve his own file (user decision
     * 2026-10-07): when it lands on `direct_manager_review` — at intake or
     * on re-submit after a return — it takes that stage's own seeded
     * `forward` row on to HR in the same transaction. The caller notifies
     * once for the whole move, so a manager set on the dean's account is
     * never prompted for a step that has already passed.
     *
     * @param  array{0: Request, 1: ?WorkflowStage, 2: ?WorkflowStage}  $move
     * @return array{0: Request, 1: ?WorkflowStage, 2: ?WorkflowStage}
     */
    private function skipManagerReviewForDean(array $move, User $actor): array
    {
        [$movedRequest, $fromStage, $toStage] = $move;

        if ($toStage?->code !== 'direct_manager_review' || ! $movedRequest->subject?->hasRole('R07')) {
            return $move;
        }

        [$movedRequest, , $toStage] = $this->applyRule(
            $movedRequest,
            $this->systemRule($movedRequest, 'direct_manager_review', 'forward'),
            'forward',
            $actor,
            null,
        );

        return [$movedRequest, $fromStage, $toStage];
    }

    /**
     * The قيد hands the file to the legal member (user decision 2026-10-31):
     * the مقرر sent every file there by hand straight after taking the قيد,
     * so landing on the committee stage as `registered` (the قيد's own rule
     * stamps it, and nothing else does) sends it on in the same transaction.
     * While Settings lets the مقرر skip the review it stays on the pending
     * list, as before. A file back from a deferral, a completion request or a
     * reopen lands on another status and is still sent by hand.
     *
     * @param  array{0: Request, 1: ?WorkflowStage, 2: ?WorkflowStage}  $move
     * @return array{0: Request, 1: ?WorkflowStage, 2: ?WorkflowStage}
     */
    private function sendToLegalReviewAtTheQaid(array $move, User $actor): array
    {
        [$movedRequest, $fromStage, $toStage] = $move;

        if ($toStage?->code !== 'receive_from_committee'
            || $movedRequest->status()->value('code') !== 'registered'
            || Setting::enabled(Setting::LEGAL_REVIEW_BYPASS)) {
            return $move;
        }

        return [$this->committeeStatus->move($movedRequest, 'send_to_legal_review', $actor), $fromStage, $toStage];
    }

    /**
     * The one canonical (non-exception) rule for a hop the code itself
     * decides on — a type-specific row outranks the generic one.
     *
     * @throws WorkflowTransitionException
     */
    private function systemRule(Request $requestRecord, string $fromStageCode, string $action): WorkflowTransition
    {
        $fromStage = $requestRecord->stageByCode($fromStageCode);

        $candidates = WorkflowTransition::query()
            ->where('from_stage_id', $fromStage->id)
            ->where('action', $action)
            ->where('is_exception', false)
            ->where(function ($query) use ($requestRecord) {
                $query->whereNull('request_type_id');

                if ($requestRecord->request_type_id !== null) {
                    $query->orWhere('request_type_id', $requestRecord->request_type_id);
                }
            })
            ->get();

        $specific = $candidates->whereNotNull('request_type_id');
        $applicable = $specific->isNotEmpty() ? $specific : $candidates->whereNull('request_type_id');

        if ($applicable->isEmpty()) {
            throw WorkflowTransitionException::transitionNotConfigured();
        }

        // A system hop names its own action/from-stage, so more than one
        // surviving row means a seeding mistake, not an actor ambiguity —
        // fail closed exactly like the actor-checked path does.
        if ($applicable->count() > 1) {
            throw WorkflowTransitionException::ambiguousConfiguration();
        }

        return $applicable->first();
    }

    /**
     * Stage 64, Track J — the one appeal outcome (`appeal_redo`) that must
     * genuinely re-enter this state machine, at a stage a human names (the
     * one the legal review found a defect at), not the next stage in
     * sequence and not a restart from scratch. See AppealOutcomeExecutor,
     * the only caller of the default `$action`/`$statusCode`/
     * `$enforceBackwardOnly` shape.
     *
     * Stage 66, Track J generalizes this into the [D] Arts. 34–37/78–79
     * reopen mechanism proper: RequestController::reopen() calls this same
     * method with `action: 'reopen'`, `statusCode: 'reopened_for_representation'`,
     * `enforceBackwardOnly: false` — a concluded request can be re-presented
     * either backward (a defect found before an already-reached later stage,
     * same direction appeal_redo always moves) or forward (e.g. a request
     * cancelled early in intake needs to resume past where it stopped), so
     * the "must not exceed current order" guard that makes sense for
     * appeal_redo's "undo a specific defect" framing would wrongly refuse
     * the forward case for a plain re-presentation.
     *
     * Unlike transition(), no workflow_transitions row is resolved or
     * required — an arbitrary jump is not something any configured rule
     * could match, so this is an out-of-band, caller-authorized override:
     * the caller, not a role/rule check, is vouching that this specific
     * reopening should happen. Unlike applySystemTransition() (a similar
     * "caller vouches" shape used for a very different reason — the Stage 57
     * intake auto-hop), this method opens its own transaction and locks the
     * row itself: it acts on an existing, potentially long-lived request
     * rather than one the caller just created microseconds ago in the same
     * transaction, so it cannot assume away a concurrent writer.
     *
     * Every other write shape (both history rows, the stageChanged()
     * notification) still mirrors applyRule()'s, so a reopening leaves the
     * exact same audit trail an ordinary transition would. `$announce: false`
     * skips that notification for a move that undoes one rather than making
     * news — the مقرر taking a meeting's results back (2026-10-25).
     *
     * @throws WorkflowTransitionException
     */
    public function reopenAtStage(
        Request $requestRecord,
        WorkflowStage $targetStage,
        User $actor,
        string $reason,
        string $action = 'appeal_redo',
        string $statusCode = 'reopened_by_appeal',
        bool $enforceBackwardOnly = true,
        bool $announce = true,
    ): Request {
        if (in_array($targetStage->code, self::REDO_EXCLUDED_STAGE_CODES, true)) {
            throw WorkflowTransitionException::invalidRedoStage();
        }

        // Workflow designer — slice 1. Every caller hands in a stage it chose
        // (a picker, or a code resolved through stageByCode()); a stage of
        // another version would move the file onto rules it was never filed
        // under. Refused here, once, rather than in each of the four callers.
        if ($requestRecord->current_stage_id !== null
            && (int) WorkflowStage::query()->whereKey($requestRecord->current_stage_id)->value('workflow_version_id') !== (int) $targetStage->workflow_version_id) {
            throw WorkflowTransitionException::stageOutsideWorkflow();
        }

        [$movedRequest, $fromStageId] = DB::transaction(function () use ($requestRecord, $targetStage, $actor, $reason, $action, $statusCode, $enforceBackwardOnly) {
            $lockedRequest = Request::query()
                ->lockForUpdate()
                ->findOrFail($requestRecord->getKey());

            $currentOrder = $lockedRequest->currentStage?->order_no;
            if ($enforceBackwardOnly && $currentOrder !== null && $targetStage->order_no > $currentOrder) {
                throw WorkflowTransitionException::redoStageMustPrecedeCurrent();
            }

            $fromStageId = $lockedRequest->current_stage_id;
            $fromStatusId = $lockedRequest->status_id;
            $statusId = RequestStatus::query()->where('code', $statusCode)->value('id');

            $lockedRequest->current_stage_id = $targetStage->id;
            $lockedRequest->status_id = $statusId;
            $lockedRequest->save();

            $occurredAt = now();

            RequestStageLog::create([
                'request_id' => $lockedRequest->id,
                'from_stage_id' => $fromStageId,
                'to_stage_id' => $targetStage->id,
                'action' => $action,
                'comment' => $reason,
                'acted_by_user_id' => $actor->id,
                'acted_at' => $occurredAt,
            ]);

            RequestStatusHistory::create([
                'request_id' => $lockedRequest->id,
                'from_status_id' => $fromStatusId,
                'to_status_id' => $statusId,
                'reason' => $reason,
                'changed_by_user_id' => $actor->id,
                'changed_at' => $occurredAt,
            ]);

            return [$lockedRequest->refresh(), $fromStageId];
        });

        if ($announce) {
            $this->notifications->stageChanged($movedRequest, $actor, $action, WorkflowStage::find($fromStageId), $targetStage);
        }

        return $movedRequest;
    }

    /**
     * Apply an already-resolved rule: validate its own constraints (comment,
     * overdue-only), write the stage/status move and its two
     * history rows, and hand back the moved request plus both stage
     * models. This is the single write shape both transition() (after its
     * actor check picks a rule) and applySystemTransition() (which skips the
     * actor check entirely) share — see AGENT_NOTES.md: WorkflowService is
     * the single write boundary, so this shape must not be duplicated.
     *
     * $lockedRequest is trusted to already reflect the current row (row
     * lock held by transition(), or a same-request fresh row for a system
     * hop) — this method does not re-fetch or re-lock it.
     *
     * @return array{0: Request, 1: ?WorkflowStage, 2: ?WorkflowStage}
     */
    /**
     * Stage 70 (Track K) — [D] Art. 20's قيد: allocate the committee reference
     * number the moment, and only the moment, a move lands the request on
     * Art. 38's code 06 (مستوفية ومقيدة — "اكتملت المتطلبات ومنحت رقمًا
     * مرجعيًا"). Art. 15 is explicit that everything before that is not a قيد,
     * which is why intake mints only a receipt.
     *
     * Keyed off the DESTINATION STATUS rather than a hardcoded stage/action
     * pair so the قيد follows the seeded map: whichever rule the seeder says
     * reaches code 06 is the rule that registers, and re-seeding that map
     * moves this with it. That is not decoration — it is how the قيد was moved
     * to the receiving body's `register` action on 2026-09-18 and back to
     * `requirements_check -> approve` in Stage 97 without editing a line of
     * this method. The gate before it (Appendix 63's بوابة 1) guards that same
     * hop, so a file is numbered only after its documents are verified.
     *
     * Allocation is conditional on there being no reference yet. Art. 99
     * ("يكون لكل معاملة رقم واحد طوال دورة حياتها") and النموذج 05 ("ولا يجوز
     * منح أكثر من رقم أساسي لنفس المعاملة لمجرد انتقالها بين مراحل العمل") both
     * forbid a second number, and this is the path a file re-walks every time
     * it comes back from `return_missing_docs`.
     *
     * The caller already holds the row lock and is inside the transition's own
     * DB transaction, which is where ArtifactNumberGenerator needs to run.
     */
    private function grantReferenceNumberIfRegistering(Request $lockedRequest, ?int $statusId): void
    {
        if ($statusId === null || $lockedRequest->reference_number !== null) {
            return;
        }

        $registeredStatusId = RequestStatus::query()->where('code', 'registered')->value('id');

        if ($registeredStatusId === null || $statusId !== $registeredStatusId) {
            return;
        }

        $lockedRequest->reference_number = $this->numbers->nextRequestReference();
    }

    private function applyRule(
        Request $lockedRequest,
        WorkflowTransition $rule,
        string $action,
        User $actor,
        ?string $comment,
    ): array {
        if ($rule->requires_comment && $comment === null) {
            throw WorkflowTransitionException::commentRequired();
        }

        $approvalLevel = $this->approvalLevel($rule);

        $fromStageId = $lockedRequest->current_stage_id;
        $fromStatusId = $lockedRequest->status_id;
        $toStageId = $this->destinationStageId($lockedRequest, $rule);
        $statusId = $this->destinationStatusId($lockedRequest, $rule);

        $lockedRequest->current_stage_id = $toStageId;
        if ($statusId !== null) {
            $lockedRequest->status_id = $statusId;
        }
        $this->grantReferenceNumberIfRegistering($lockedRequest, $statusId);
        $lockedRequest->save();

        $occurredAt = now();

        RequestStageLog::create([
            'request_id' => $lockedRequest->id,
            'from_stage_id' => $fromStageId,
            'to_stage_id' => $toStageId,
            'action' => $action,
            'comment' => $comment,
            'acted_by_user_id' => $actor->id,
            'acted_at' => $occurredAt,
        ]);

        if ($approvalLevel !== null) {
            Approval::create([
                'request_id' => $lockedRequest->id,
                'level' => $approvalLevel,
                'role_id' => $rule->required_role_id,
                'approved_by_user_id' => $actor->id,
                'action' => $action,
                'comment' => $comment,
                'approved_at' => $occurredAt,
            ]);
        }

        // A configured status is stamped and recorded on every move, even
        // when adjacent stages share a broad status such as `in_review`.
        // That preserves the exact rule outcome alongside the stage log.
        if ($statusId !== null) {
            RequestStatusHistory::create([
                'request_id' => $lockedRequest->id,
                'from_status_id' => $fromStatusId,
                'to_status_id' => $statusId,
                'reason' => $comment,
                'changed_by_user_id' => $actor->id,
                'changed_at' => $occurredAt,
            ]);
        }

        // The stage rows travel out so the notification can name where the
        // work came from without a second lookup.
        return [
            $lockedRequest->refresh(),
            WorkflowStage::find($fromStageId),
            WorkflowStage::find($toStageId),
        ];
    }

    /**
     * The actor's roles, plus any a live meeting with this request on its
     * agenda lends their seat (SeatDutyGrant) — so a stand-in chair records the
     * decision on their own meeting's items and on nothing else. One method for
     * both readers, so the button preview and the endpoint cannot disagree.
     */
    private function actorRoleIds(Request $requestRecord, User $actor): Collection
    {
        return $actor->roles()->pluck('roles.id')
            ->merge(app(SeatDutyGrant::class)->roleIdsForRequest($actor, $requestRecord));
    }

    /**
     * The single predicate deciding whether $actor may use $rule right now,
     * shared by BOTH transition() and availableTransitions(). This is the
     * load-bearing correctness property from the direct-manager redesign
     * (see AGENT_NOTES.md): if the preview and the execution check ever
     * diverge, the UI could offer a button execution refuses, or hide one it
     * would accept.
     *
     * All three gates must hold:
     *   - the existing role check, preserved exactly;
     *   - if the row is manager-gated, the actor must be the active,
     *     non-deleted manager of صاحب العلاقة — the employee the request is
     *     ABOUT (Stage 95), who is the filer on an ordinary self-filed
     *     intake — with no fallback of any kind: only that manager may
     *     delegate, and a subject with no manager assigned (or whose manager
     *     has left or been deactivated) has a request that cannot be
     *     delegated at all;
     *   - if the row is status-gated, the request's CURRENT status must
     *     match — this is what makes three-way administrative routing
     *     enforceable rather than decorative.
     */
    private function actorMayUse(WorkflowTransition $rule, Request $requestRecord, User $actor, Collection $actorRoleIds): bool
    {
        // Workflow designer — slice 4: an outcome that waits on a checklist is
        // an attestation like approve, so the same parties are kept off it.
        if (($rule->action === 'approve' || $rule->requires_checks) && $this->actorIsAnInterestedParty($requestRecord, $actor)) {
            return false;
        }

        if ($rule->required_role_id !== null && ! $actorRoleIds->contains($rule->required_role_id)) {
            return false;
        }

        // A rule naming no role, no manager and no filer names nobody. The
        // designer refuses one; this keeps a hand-edited row from being
        // everyone's (Nabd's security review, 2026-11-21).
        if ($rule->required_role_id === null && ! $rule->requires_submitter_manager && ! $rule->requires_creator) {
            return false;
        }

        // A manager-gated row is the subject's own direct manager's decision
        // and, while that manager is live, nobody else's — an admin
        // included. 2026-09-26 (user decision): R08 may act only when there
        // is NO live manager, because otherwise the file stalls with no
        // action for anyone. Never on its own file, or the fallback would be
        // a way for an admin to skip review of their own request.
        if ($rule->requires_submitter_manager
            && ! $this->actorIsSubjectsActiveManager($requestRecord, $actor)
            && ! $this->adminMayUnstick($requestRecord, $actor)) {
            return false;
        }

        // A creator-gated row (`submit`) is the filer's and nobody else's: a
        // request the direct manager returned goes back to whoever filed it,
        // whatever their role — an on-behalf filer included (Stage 95).
        if ($rule->requires_creator && $requestRecord->created_by_user_id !== $actor->id) {
            return false;
        }

        if ($rule->required_status_id !== null && $rule->required_status_id !== $requestRecord->status_id) {
            return false;
        }

        return true;
    }

    /**
     * Is $actor the manager of the employee this request is ABOUT, and is
     * that manager link actually live — not soft-deleted (the default
     * Eloquent scope already excludes trashed rows) and not deactivated? A
     * dangling manager_id (the manager left, or was never set) simply fails
     * the gate — there is no override to fall through to, so the request
     * cannot be delegated until a live manager is assigned.
     *
     * Stage 95 — the subject, not the creator. [D] Appendix 6 row 2 gives
     * الإحالة للجهة المعنية to **صاحب العلاقة's own** الرئيس المباشر, and
     * before this stage a file raised on an employee's behalf went to the
     * clerk's manager instead, silently. Two other copies of this rule must
     * stay in step or the gate, the workspace and the prompt name three
     * different people: RequestVisibility::apply()'s SQL clause (so that
     * manager can open the file) and NotificationDispatcher's own resolver
     * (so that manager is the one told).
     */
    private function actorIsSubjectsActiveManager(Request $requestRecord, User $actor): bool
    {
        return $this->subjectsLiveManagerId($requestRecord) === $actor->id;
    }

    /**
     * The id of صاحب العلاقة's manager if that link is live (set, not
     * soft-deleted — the default scope excludes trashed rows — and active),
     * else null. A dangling link counts as no manager.
     */
    public function subjectsLiveManagerId(Request $requestRecord): ?int
    {
        $managerId = $requestRecord->subject_user_id === null
            ? null
            : User::query()->whereKey($requestRecord->subject_user_id)->value('manager_id');

        if ($managerId === null) {
            return null;
        }

        return User::query()->whereKey($managerId)->where('is_active', true)->exists()
            ? (int) $managerId
            : null;
    }

    /** R08's fallback on a manager-gated row: only a manager-less file, never its own. */
    private function adminMayUnstick(Request $requestRecord, User $actor): bool
    {
        return $actor->hasRole('R08')
            && ! $this->actorIsAnInterestedParty($requestRecord, $actor)
            && $this->subjectsLiveManagerId($requestRecord) === null;
    }

    /**
     * Stage 95 — is the actor either the filer or صاحب العلاقة?
     *
     * One predicate for both self-action refusals above, so the enforcement
     * and the button preview cannot disagree about who is disqualified —
     * the same reason actorMayUse() exists at all.
     */
    private function actorIsAnInterestedParty(Request $requestRecord, User $actor): bool
    {
        return $requestRecord->created_by_user_id === $actor->id
            || $requestRecord->subject_user_id === $actor->id;
    }

    /**
     * The one rule an actor's click resolves to, or null when that is
     * ambiguous. Two matches are fine when exactly one is the normal path:
     * the other is an exception (R08's `submit` override beside the creator
     * row) that exists for people the normal row excludes, so an actor who
     * satisfies both is simply on the normal path.
     *
     * @param  Collection<int, WorkflowTransition>  $allowed
     */
    private function pickRule(Collection $allowed): ?WorkflowTransition
    {
        if ($allowed->count() === 1) {
            return $allowed->first();
        }

        $normal = $allowed->reject(fn (WorkflowTransition $rule) => $rule->is_exception);

        return $normal->count() === 1 ? $normal->first() : null;
    }

    /**
     * Resolve rules for this type, letting type-specific rows replace generic
     * rows for the same stage/action rather than competing with them.
     *
     * @return Collection<int, WorkflowTransition>
     */
    private function transitionCandidates(Request $requestRecord, string $action): Collection
    {
        $candidates = WorkflowTransition::query()
            ->where('from_stage_id', $requestRecord->current_stage_id)
            ->where('action', $action)
            ->whereNotIn('action', self::REMOVED_ACTIONS)
            ->where(function ($query) use ($requestRecord) {
                $query->whereNull('request_type_id');

                if ($requestRecord->request_type_id !== null) {
                    $query->orWhere('request_type_id', $requestRecord->request_type_id);
                }
            })
            ->get();

        $specific = $candidates->whereNotNull('request_type_id')->values();

        return $specific->isNotEmpty()
            ? $specific
            : $candidates->whereNull('request_type_id')->values();
    }

    /**
     * جهة الاعتماد (user decision 2026-10-17): the committee's approving rows
     * lead to العميد's stage, and a file the chair gave to الوزير goes to the
     * ministry stage instead. Each authority is one step; both then land on
     * the مقرر's review through their own seeded row (2026-10-25), and the
     * مقرر's return goes back to whichever one decided (authorityArrival()).
     * A null authority (a file decided before this existed) keeps the dean's row.
     */
    private function destinationStageId(Request $requestRecord, WorkflowTransition $rule): int
    {
        if ($rule->action === 'return_to_authority') {
            return $this->authorityArrival($requestRecord)['stage_id'] ?? $rule->to_stage_id;
        }

        if (! $this->routesToMinister($requestRecord, $rule)) {
            return $rule->to_stage_id;
        }

        return $requestRecord->stageByCode('local_governance_ministry')->id;
    }

    /**
     * A plain approve, or a decline the minister is to decide (2026-10-18:
     * the committee only recommends), arrives as بانتظار الاعتماد المركزي
     * (Art. 31) at the ministry; a conditional one keeps its own
     * `approved_with_conditions`.
     */
    private function destinationStatusId(Request $requestRecord, WorkflowTransition $rule): ?int
    {
        if ($rule->action === 'return_to_authority') {
            return $this->authorityArrival($requestRecord)['status_id'] ?? $rule->set_status_id;
        }

        if (! $this->routesToMinister($requestRecord, $rule) || $rule->action === 'conditional_approve') {
            return $rule->set_status_id;
        }

        return RequestStatus::query()->where('code', 'awaiting_central_approval')->value('id');
    }

    /**
     * 2026-10-25 — where the authority decided from, for the مقرر's return:
     * the from-stage of the latest move onto the file's current (review)
     * stage, and the status the file held just before it. That one read
     * covers the dean, the minister and a file R08 escalated to the ministry
     * (which waits there as `in_review`), with no list of authorities to keep
     * in step. Both rows are written in the same applyRule() call, so the
     * stage log and the status history agree.
     *
     * @return array{stage_id: int, status_id: ?int}|null
     */
    private function authorityArrival(Request $requestRecord): ?array
    {
        $arrival = RequestStageLog::query()
            ->where('request_id', $requestRecord->id)
            ->where('to_stage_id', $requestRecord->current_stage_id)
            ->whereColumn('from_stage_id', '!=', 'to_stage_id')
            ->latest('id')
            ->first();

        if ($arrival?->from_stage_id === null) {
            return null;
        }

        $history = RequestStatusHistory::query()
            ->where('request_id', $requestRecord->id)
            ->where('to_status_id', $requestRecord->status_id)
            ->latest('id')
            ->first();

        return ['stage_id' => (int) $arrival->from_stage_id, 'status_id' => $history?->from_status_id];
    }

    private function routesToMinister(Request $requestRecord, WorkflowTransition $rule): bool
    {
        return $requestRecord->approving_authority === 'minister'
            && in_array($rule->action, ['approve', 'conditional_approve', 'reject_by_committee'], true)
            && $rule->fromStage()->value('code') === 'receive_from_committee';
    }

    /** Only normal `approve` moves belong in the approval-specific ledger. */
    private function approvalLevel(WorkflowTransition $rule): ?int
    {
        if ($rule->action !== 'approve' || $rule->is_exception) {
            return null;
        }

        return self::APPROVAL_LEVELS[$rule->fromStage()->value('code')] ?? null;
    }

    /** See TERMINAL_STATUS_CODES. */
    private function hasTerminalStatus(Request $requestRecord): bool
    {
        return $requestRecord->status()->whereIn('code', self::TERMINAL_STATUS_CODES)->exists();
    }
}
