<?php

namespace App\Services;

use App\Jobs\SendNotificationJob;
use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use App\Rules\TicketTargetUnit;
use Illuminate\Support\Facades\DB;

/**
 * #1699 (phase 1): the single implementation of the accept/complete ticket
 * transitions.
 *
 * Before this service, `Api\TicketController::accept()/complete()` and
 * `TicketsInboxFlow::acceptTicket()` / the completed branch of
 * `submitAction()` carried the same guards twice, kept in step only by
 * "mirrors" comments (#1564, #1609, #1620, #1675, #1686, #1662). Phase 2 moved
 * reject/forward here in #2143; assign/update remain a follow-up.
 *
 * Contract (binding, see issue #1699 gate):
 *  - The lock is the SAME raw spelling both test harnesses intercept:
 *    `SELECT ... FOR UPDATE` inside `DB::transaction`. Eloquent
 *    `lockForUpdate()` is NOT equivalent to `fakeLockedTicketRow()`.
 *  - `unit_id` IS read from the locked row (#2378): callers pass the
 *    caller's accessible-unit set as `$accessibleUnitIds` (nullable for
 *    internal callers), and the service re-checks membership against the
 *    locked unit before writing. The API/web fake rows carry `unit_id` so the
 *    locked scope check can run under the lock, not only on the bound model.
 *  - `archived_at` is only read as `$row->archived_at ?? null`: the web accept
 *    fake row omits the column.
 *  - Lock order: one ticket lock per transition, plus at most one ordered
 *    parent-task lock (#1990), always taken AFTER the ticket lock and in
 *    ascending id order. The completed branch of `submitAction()` used to take
 *    two ticket locks; this service takes one. `forward()` additionally locks
 *    the destination unit row (#2307) AFTER the ticket lock — the inbox bulk
 *    branch takes the same two locks in the same order via `lockTargetUnit()`.
 *  - The parent-task decision lives in `completableTaskIds()`. Every path that
 *    closes tickets must call it (after writing the status) instead of
 *    re-spelling the open-sibling count.
 *  - The per-method status rule is preserved exactly:
 *      accept  — locked status equals the status that was read, and that
 *                status is one of `created`/`forwarded`;
 *      complete — locked status is `accepted`;
 *      reject  — locked status is one of `Ticket::OPEN_STATUSES` (#1609);
 *      forward — only the closed guard (#929); no status rule, matching the
 *                two single-ticket web paths it replaces. A repeat forward
 *                to the row's current unit while already `forwarded` is a
 *                no-op (#2442).
 *  - The service never calls `auth()`, `session()` or `Storage`. The actor id
 *    is a parameter (#836); the adapters keep permission checks, request
 *    validation, scoped reads, file storage and user-facing messages.
 *  - `ActivityLog` is unchanged by phase 1 (D4): `$audit` exists only so the
 *    web accept path can keep writing its audit row inside the same
 *    transaction.
 *  - #1909: `accept()`/`complete()` notify the ticket creator through
 *    `SendNotificationJob` (types `ticket_accepted`/`ticket_completed`),
 *    skipped when the creator is null or is the actor. The dispatch is
 *    deferred with `DB::afterCommit` because both methods run inside
 *    `DB::transaction`: a rolled-back transition must never notify.
 */
final class TicketTransitionService
{
    /**
     * Accept a ticket on behalf of its current assignee.
     *
     * @param  bool  $audit  web path only: also write an `activity_logs` row (D4)
     * @param  array<int|string>|null  $accessibleUnitIds
     */
    public function accept(Ticket $ticket, int $actorId, bool $audit = false, ?array $accessibleUnitIds = null): TicketTransitionResult
    {
        return DB::transaction(function () use ($ticket, $actorId, $audit, $accessibleUnitIds): TicketTransitionResult {
            $row = self::lockTicket($ticket->id);

            $failures = $this->acceptFailures($ticket, $row, $actorId, $accessibleUnitIds);

            if ($failures !== []) {
                return TicketTransitionResult::failed($failures);
            }

            $oldStatus = $ticket->status;

            $ticket->update([
                'status' => 'accepted',
                'current_assignee_id' => $actorId,
                'accepted_at' => now(),
            ]);

            $ticket->activities()->create([
                'user_id' => $actorId,
                'action' => 'accepted',
                'description' => 'تیکت توسط کارشناس تایید شد و مسئولیت آن پذیرفته شد.',
            ]);

            if ($audit) {
                ActivityLogService::updated(
                    $ticket,
                    ['status' => $oldStatus],
                    ['status' => 'accepted'],
                    "پذیرش تیکت {$ticket->ticket_code}"
                );
            }

            $this->notifyCreator($ticket, $actorId, 'ticket_accepted', 'تیکت شما پذیرفته شد', 'توسط کارشناس پذیرفته شد');

            return TicketTransitionResult::success($ticket);
        });
    }

    /**
     * Complete an accepted ticket on behalf of its current assignee.
     *
     * @param  list<array{path: string, file_name: string, file_size: int}>  $attachments  files already on disk (the adapter stores them before this call)
     * @param  array<int|string>|null  $accessibleUnitIds
     */
    public function complete(Ticket $ticket, int $actorId, string $note = '', array $attachments = [], ?array $accessibleUnitIds = null): TicketTransitionResult
    {
        return DB::transaction(function () use ($ticket, $actorId, $note, $attachments, $accessibleUnitIds): TicketTransitionResult {
            $row = self::lockTicket($ticket->id);

            $failures = $this->completeFailures($ticket, $row, $actorId, $accessibleUnitIds);

            if ($failures !== []) {
                return TicketTransitionResult::failed($failures);
            }

            $ticket->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            $todoCompleted = false;

            // #1990: the parent-task decision is shared with the inbox's bulk
            // branch and is taken under the parent row's lock.
            if ($ticket->task_id) {
                if ($this->completableTaskIds([(int) $ticket->task_id]) !== []) {
                    $task = $ticket->task;

                    if ($task !== null) {
                        $task->update(['is_completed' => true]);
                        $todoCompleted = true;
                    }
                }
            }

            $activity = $ticket->activities()->create([
                'user_id' => $actorId,
                'action' => 'completed',
                'description' => $note !== ''
                    ? "تیکت مختومه شد. گزارش نهایی: {$note}"
                    : 'تیکت مختومه شد.',
                'to_unit_id' => $ticket->unit_id,
            ]);

            foreach ($attachments as $stored) {
                $ticket->attachments()->create([
                    'user_id' => $actorId,
                    'activity_id' => $activity->id,
                    'file_path' => $stored['path'],
                    'file_name' => $stored['file_name'],
                    'file_size' => $stored['file_size'],
                ]);
            }

            $this->notifyCreator($ticket, $actorId, 'ticket_completed', 'تیکت شما مختومه شد', 'مختومه شد');

            return TicketTransitionResult::success($ticket, $todoCompleted);
        });
    }

    /**
     * Reject an open ticket. The web inbox and `POST /api/tickets/{id}/reject`
     * share this method (#2143).
     *
     * Status rule: the LOCKED row must not be closed (#929: `completed`,
     * `rejected` or an `archived_at` stamp) and must still be one of
     * `Ticket::OPEN_STATUSES`. `current_assignee_id`, `accepted_at` and
     * `completed_at` are deliberately left untouched (#1609) — the activity
     * row's `user_id` is the rejecter record.
     *
     * #1990 survives the move: rejecting the last open ticket completes its
     * parent task through the same locked decision completion uses, and the
     * `Todo` model update (not a mass update) keeps `Todo::updated` firing.
     *
     * `reason` is API-only (owner decision on #2143): the web sends null and
     * the description stays byte-identical to the pre-service text. No creator
     * notification and no `ActivityLog` — exactly the web behaviour this
     * replaces.
     *
     * @param  array<int|string>|null  $accessibleUnitIds
     */
    public function reject(Ticket $ticket, int $actorId, ?string $reason = null, ?array $accessibleUnitIds = null): TicketTransitionResult
    {
        return DB::transaction(function () use ($ticket, $actorId, $reason, $accessibleUnitIds): TicketTransitionResult {
            $row = self::lockTicket($ticket->id);

            $failures = $this->rejectFailures($row, $accessibleUnitIds);

            if ($failures !== []) {
                return TicketTransitionResult::failed($failures);
            }

            $ticket->update(['status' => 'rejected']);

            $todoCompleted = false;

            // #1990: the parent-task decision is taken under the parent row's
            // lock after the closing status is written.
            if ($ticket->task_id) {
                $doneTaskIds = $this->completableTaskIds([(int) $ticket->task_id]);

                if ($doneTaskIds !== []) {
                    // Model update, not a mass update: `Todo::updated` must
                    // fire so the report/dashboard caches are invalidated.
                    Todo::query()
                        ->whereIn('id', $doneTaskIds)
                        ->get()
                        ->each(fn (Todo $task) => $task->update(['is_completed' => true]));

                    $todoCompleted = true;
                }
            }

            $description = 'تیکت توسط واحد '.$this->actorUnitName($actorId).' رد شد.';

            if ($reason !== null && $reason !== '') {
                $description .= ' دلیل: '.$reason;
            }

            $ticket->activities()->create([
                'user_id' => $actorId,
                'action' => 'rejected',
                'description' => $description,
            ]);

            return TicketTransitionResult::success($ticket, $todoCompleted);
        });
    }

    /**
     * Forward a ticket to another unit. Both single-ticket web paths (the
     * `forward()` method and the forward branch of `submitAction()`) and
     * `POST /api/tickets/{id}/forward` share this method (#2143). The bulk
     * branch does its set-based move itself but shares the destination lock
     * and predicate via `lockTargetUnit()` / `TicketTargetUnit::isEligible()`
     * (#2307).
     *
     * Status rule: only the closed guard (#929) applies — forwarding is
     * deliberately allowed from every open status, matching the web paths this
     * replaces. The destination's eligibility (`is_active` and
     * `can_receive_tickets`) is the adapter's `TicketTargetUnit` rule — AND, as
     * of #2307, re-applied here on the LOCKED destination row: the adapter
     * validated before this transaction, so a concurrent
     * `toggleTicketCapability`/deactivation could otherwise commit in the
     * window and the ticket would land in a unit that no longer accepts
     * tickets. The lock also serialises the move against that toggle.
     *
     * The destination name is resolved here from the locked row, never taken
     * from the caller (#818) and never from the adapter's preload (#2307): it
     * lands in the activity description. The destination unit is notified
     * inside the same transaction, and the attachments the adapter already
     * stored are recorded against the new activity row. No `ActivityLog` and no
     * creator notification.
     *
     * #2442 (following #2434 on assign): forwarding to the unit the locked row
     * already sits in while `status = 'forwarded'` is a retry, not a
     * transition. With no attachments it succeeds without writing the ticket
     * row, creating a `forwarded` Activity or notifying the unit — even when
     * an assignee exists, so a late retry cannot unassign the ticket or clear
     * `accepted_at`. A non-empty note is new information: only its Activity is
     * recorded, with no unit notification. Attachments opt out of the no-op
     * (the adapter already stored them before this transaction, so skipping
     * the write would orphan the files). The check runs after the
     * lock/scope/closed/destination gates, leaving their order (#2378/#929/#2307)
     * unchanged.
     *
     * @param  list<array{path: string, file_name: string, file_size: int}>  $attachments
     * @param  array<int|string>|null  $accessibleUnitIds
     */
    public function forward(
        Ticket $ticket,
        int $actorId,
        int $targetUnitId,
        ?string $note = null,
        array $attachments = [],
        ?array $accessibleUnitIds = null,
    ): TicketTransitionResult {
        return DB::transaction(function () use ($ticket, $actorId, $targetUnitId, $note, $attachments, $accessibleUnitIds): TicketTransitionResult {
            $row = self::lockTicket($ticket->id);

            if ($row === null) {
                return TicketTransitionResult::failed([TicketTransitionFailure::Missing]);
            }

            if (! self::lockRowInScope($row, $accessibleUnitIds)) {
                return TicketTransitionResult::failed([TicketTransitionFailure::OutOfScope]);
            }

            if (self::isClosed($row)) {
                return TicketTransitionResult::failed([TicketTransitionFailure::Closed]);
            }

            // #2307 (audit #2266 F-12): the adapter's `TicketTargetUnit`
            // validation ran before this transaction. Lock the destination row
            // and re-apply the shared predicate on the locked read, so a
            // concurrent toggle/deactivation cannot commit between the check
            // and the move, and read the name from that same row.
            $targetUnit = self::lockTargetUnit($targetUnitId);

            if ($targetUnit === null) {
                return TicketTransitionResult::failed([TicketTransitionFailure::MissingTargetUnit]);
            }

            if (! TicketTargetUnit::isEligible($targetUnit)) {
                return TicketTransitionResult::failed([TicketTransitionFailure::IneligibleTarget]);
            }

            $targetUnitName = (string) $targetUnit->name;

            $description = 'ارجاع تیکت به واحد: '.$targetUnitName;

            if ($note !== null && $note !== '') {
                $description .= ' | توضیحات: '.$note;
            }

            $isRepeatSameUnitForward = (int) $row->unit_id === $targetUnitId
                && (string) $row->status === 'forwarded'
                && $attachments === [];

            if ($isRepeatSameUnitForward) {
                if ($note !== null && $note !== '') {
                    $ticket->activities()->create([
                        'user_id' => $actorId,
                        'action' => 'forwarded',
                        'description' => $description,
                        'to_unit_id' => $targetUnitId,
                    ]);
                }

                return TicketTransitionResult::success($ticket);
            }

            $ticket->update([
                'unit_id' => $targetUnitId,
                'status' => 'forwarded',
                'current_assignee_id' => null,
                // #2434: forwarding puts the ticket back in the "waiting for
                // acceptance" state, so a previous acceptance timestamp is stale.
                'accepted_at' => null,
            ]);

            $activity = $ticket->activities()->create([
                'user_id' => $actorId,
                'action' => 'forwarded',
                'description' => $description,
                'to_unit_id' => $targetUnitId,
            ]);

            // #818/#2143: notify the destination unit inside the transaction,
            // so a failed fan-out rolls the move back instead of leaving a
            // ticket forwarded silently.
            NotificationService::notifyUnit(
                $targetUnitId,
                'ticket_forwarded',
                'تیکت ارجاع شد',
                "تیکت #{$ticket->ticket_code} به واحد شما ارجاع شد - موضوع: {$ticket->subject}",
                '/tickets/inbox'
            );

            foreach ($attachments as $stored) {
                $ticket->attachments()->create([
                    'user_id' => $actorId,
                    'activity_id' => $activity->id,
                    'file_path' => $stored['path'],
                    'file_name' => $stored['file_name'],
                    'file_size' => $stored['file_size'],
                ]);
            }

            return TicketTransitionResult::success($ticket);
        });
    }

    /**
     * #1990: the parent-task completion decision, shared by the single
     * transition, the inbox's bulk branch and the reject path. Callers must
     * already be inside a transaction and must have written the closing status
     * of their tickets before calling this.
     *
     * The parent lock is what serialises two concurrent completions of the
     * last open tickets. #1609 claimed both would complete the task and that
     * this was a benign outcome; that is false under READ COMMITTED: neither
     * transaction can see the other's uncommitted UPDATE, both read one open
     * sibling, and NEITHER completes the task. The lock must be taken BEFORE
     * the count — a lock taken after the count proves nothing.
     *
     * Locking the sibling tickets is not an option: every caller already holds
     * its own ticket lock, so A-waits-for-B / B-waits-for-A is a deadlock. The
     * parent row is the only shared anchor, and it is always taken AFTER the
     * ticket lock, in ascending id order (the bulk path's order), so the two
     * paths can never form a cycle.
     *
     * #1728: a task is completable when it has no ticket left under the shared
     * OPEN predicate. A missing key in the grouped count means "all closed",
     * never "unknown".
     *
     * Spelling: Eloquent `lockForUpdate()`, NEVER a facade
     * `DB::select(... FOR UPDATE)` — the ticket test harnesses intercept every
     * facade select containing the uppercase "FOR UPDATE" and answer with the
     * faked TICKET row (TicketApiTest, TicketsInboxLivewireTest, TodoLivewireTest,
     * TicketTransitionNotificationTest). Eloquent goes through the connection
     * and is safe.
     *
     * @param  array<int, int|string|null>  $taskIds
     * @return list<int>
     */
    public function completableTaskIds(array $taskIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $taskIds),
            static fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return [];
        }

        // Ascending id order: the same order the bulk path uses, so two callers
        // sharing several parents cannot hold each other's rows.
        $locked = Todo::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->all();

        if ($locked === []) {
            return [];
        }

        $openCounts = Ticket::query()
            ->whereIn('task_id', $locked)
            ->open()
            ->selectRaw('task_id, count(*) as open_count')
            ->groupBy('task_id')
            ->pluck('open_count', 'task_id');

        return array_values(array_filter(
            $locked,
            static fn (int $id): bool => ! $openCounts->has($id),
        ));
    }

    /**
     * #1909: the creator is the one party no other channel informs.
     * Deferred with afterCommit: a rolled-back transition (or a later failure
     * in the same transaction) must never notify. Production runs the `redis`
     * queue (.env.example), so an in-transaction dispatch would be visible to
     * a worker before the row it describes is committed.
     */
    private function notifyCreator(Ticket $ticket, int $actorId, string $type, string $title, string $verb): void
    {
        $creatorId = $ticket->user_id;

        if ($creatorId === null || (int) $creatorId === $actorId) {
            return;
        }

        $creatorId = (int) $creatorId;
        $ticketId = (int) $ticket->id;
        $code = (string) $ticket->ticket_code;
        $subject = (string) $ticket->subject;

        DB::afterCommit(function () use ($creatorId, $type, $title, $verb, $ticketId, $code, $subject): void {
            SendNotificationJob::dispatch(
                $creatorId,
                $type,
                $title,
                "تیکت #{$code} {$verb} - موضوع: {$subject}",
                'o-ticket',
                'text-info',
                route('tickets.inbox', $ticketId),
                ['ticket_id' => $ticketId],
            );
        });
    }

    /**
     * #929/#1683: the one closed-ticket definition. An `archived_at` timestamp
     * counts as closed even while the status still reads an open value.
     */
    public static function isClosed(?object $row): bool
    {
        if ($row === null) {
            return false;
        }

        return in_array($row->status, ['completed', 'rejected'], true)
            || ($row->archived_at ?? null) !== null;
    }

    /**
     * The raw lock both harnesses (`TicketApiTest::fakeLockedTicketRow`,
     * `TicketsInboxLivewireTest::fakeLockedTicketRow`) intercept. Keep the
     * column list to what the predicates read, including `unit_id` (#2378:
     * the scope check runs against the locked row's current unit).
     *
     * #2140: public and static so the attachment upload path shares the exact
     * same lock instead of copying a third `SELECT ... FOR UPDATE`. Callers
     * MUST already be inside a transaction, and must call `isClosed()` and the
     * scope predicate on the returned row.
     */
    public static function lockTicket(int $ticketId): ?object
    {
        // #2453: the update diff reads subject, content, priority, deadline and
        // user_id from this same locked snapshot (no migration; extra columns
        // are ignored by the transition callers).
        $locked = DB::select(
            'SELECT id, status, current_assignee_id, archived_at, unit_id, subject, content, priority, deadline, user_id FROM tickets WHERE id = ? FOR UPDATE',
            [$ticketId]
        );

        return $locked[0] ?? null;
    }

    /**
     * #2378: membership in the caller's accessible-unit set, compared as ints.
     * `null` means the caller (web/API adapter) did not supply a scope — an
     * internal direct call keeps its previous behaviour. Membership (not
     * equality with the bound model's unit) is the criterion: a forward inside
     * the caller's subtree stays legitimate.
     *
     * @param  array<int|string>|null  $accessibleUnitIds
     */
    private static function lockRowInScope(object $row, ?array $accessibleUnitIds): bool
    {
        if ($accessibleUnitIds === null) {
            return true;
        }

        return in_array((int) $row->unit_id, array_map('intval', array_values($accessibleUnitIds)), true);
    }

    /**
     * #2307: the destination-unit lock shared by `forward()` and the inbox's
     * bulk forward branch. Callers MUST already be inside a transaction, and
     * MUST re-apply `TicketTargetUnit::isEligible()` to the returned row — the
     * adapter's validation ran before the transaction, so the row it saw is
     * only a hint. Lock order is tickets first, then this unit row, on every
     * path (the same order the ticket locks are already taken in).
     *
     * Eloquent `lockForUpdate()` on purpose, not the raw `DB::select` spelling
     * `lockTicket()` uses: the test harnesses answer EVERY raw `FOR UPDATE`
     * probe with a fabricated ticket row, so a raw unit lock would be served
     * that fixture instead of the unit.
     */
    public static function lockTargetUnit(int $targetUnitId): ?Unit
    {
        return Unit::query()
            ->whereKey($targetUnitId)
            ->lockForUpdate()
            ->first();
    }

    /**
     * @param  array<int|string>|null  $accessibleUnitIds
     * @return list<TicketTransitionFailure>
     */
    private function acceptFailures(Ticket $ticket, ?object $row, int $actorId, ?array $accessibleUnitIds = null): array
    {
        if ($row === null) {
            return [TicketTransitionFailure::Missing];
        }

        $failures = [];

        if (! self::lockRowInScope($row, $accessibleUnitIds)) {
            $failures[] = TicketTransitionFailure::OutOfScope;
        }

        $readStatus = (string) $ticket->status;

        if (! in_array($readStatus, ['created', 'forwarded'], true)
            || (string) $row->status !== $readStatus) {
            $failures[] = TicketTransitionFailure::StatusMismatch;
        }

        if ((int) $ticket->current_assignee_id !== $actorId) {
            $failures[] = TicketTransitionFailure::AssigneeMismatch;
        }

        if ((int) $row->current_assignee_id !== (int) $ticket->current_assignee_id) {
            $failures[] = TicketTransitionFailure::AssigneeRaced;
        }

        if (self::isClosed($row)) {
            $failures[] = TicketTransitionFailure::Closed;
        }

        return $failures;
    }

    /**
     * @param  array<int|string>|null  $accessibleUnitIds
     * @return list<TicketTransitionFailure>
     */
    private function completeFailures(Ticket $ticket, ?object $row, int $actorId, ?array $accessibleUnitIds = null): array
    {
        if ($row === null) {
            return [TicketTransitionFailure::Missing];
        }

        $failures = [];

        if (! self::lockRowInScope($row, $accessibleUnitIds)) {
            $failures[] = TicketTransitionFailure::OutOfScope;
        }

        if (self::isClosed($row)) {
            $failures[] = TicketTransitionFailure::Closed;
        }

        if ((string) $row->status !== 'accepted') {
            $failures[] = TicketTransitionFailure::StatusMismatch;
        }

        if ((int) $ticket->current_assignee_id !== $actorId) {
            $failures[] = TicketTransitionFailure::AssigneeMismatch;
        }

        if ((int) $row->current_assignee_id !== (int) $ticket->current_assignee_id) {
            $failures[] = TicketTransitionFailure::AssigneeRaced;
        }

        return $failures;
    }

    /**
     * The reject status rule (#1609): closed wins as its own failure, and a
     * locked status outside `Ticket::OPEN_STATUSES` is a status mismatch.
     *
     * @param  array<int|string>|null  $accessibleUnitIds
     * @return list<TicketTransitionFailure>
     */
    private function rejectFailures(?object $row, ?array $accessibleUnitIds = null): array
    {
        if ($row === null) {
            return [TicketTransitionFailure::Missing];
        }

        $failures = [];

        if (! self::lockRowInScope($row, $accessibleUnitIds)) {
            $failures[] = TicketTransitionFailure::OutOfScope;
        }

        if (self::isClosed($row)) {
            $failures[] = TicketTransitionFailure::Closed;
        }

        if (! in_array((string) $row->status, Ticket::OPEN_STATUSES, true)) {
            $failures[] = TicketTransitionFailure::StatusMismatch;
        }

        return $failures;
    }

    /**
     * #818: the reject activity names the actor's unit. The web path used
     * `auth()->user()->person?->unit?->name`; the service resolves the same
     * value from the actor id (#836) and falls back to «بدون واحد».
     */
    private function actorUnitName(int $actorId): string
    {
        $name = User::query()->find($actorId)?->person?->unit?->name;

        return (string) ($name ?? 'بدون واحد');
    }
}
