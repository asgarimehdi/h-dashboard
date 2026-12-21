<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\TodoIndexRequest;
use App\Http\Requests\UnitScopedRequest;
use App\Http\Resources\TodoResource;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use App\Rules\StrictInteger;
use App\Services\AccessService;
use App\Support\ApiError;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class TodoController extends Controller
{
    public function index(TodoIndexRequest $request): AnonymousResourceCollection
    {
        // Issue #1750: `date`, `month` and `year` used to reach the query
        // builder unvalidated — a garbage `date`/`year` became an invalid
        // Postgres literal (500), and a garbage `month` was silently padded to
        // `00` (200 with 0 rows). Validation now lives in TodoIndexRequest.
        $validated = $request->validated();

        $accessibleIds = $request->accessibleIds();
        $userId = $request->user()->id;

        // Null-unit contract (#917): the same grouped predicate as
        // getEvents()/AccessibleTodo — a null-unit todo belongs to its
        // creator. Written out instead of ->accessibleTo(): PHPStan cannot
        // resolve a trait/model local scope without larastan. The whereIn
        // stays unconditional so an empty scope compiles to `0 = 1`.
        $query = Todo::query()
            ->where(function ($q) use ($accessibleIds, $userId): void {
                $q->whereIn('unit_id', $accessibleIds);

                if ($userId !== null) {
                    $q->orWhere(fn ($qq) => $qq->whereNull('unit_id')->where('user_id', $userId));
                }
            })
            ->with('unit:id,name');

        if ($request->filled('date')) {
            // Postgres rejects several strings the `date` rule accepts (e.g.
            // `26-07-15`), so bind a normalized Y-m-d literal, never the raw input.
            $query->whereDate('start_at', Carbon::parse($validated['date'])->toDateString());
        }

        if ($request->filled('month') && $request->filled('year')) {
            // A well-formed lone `month` or `year` still applies no filter: the
            // pair is required, as before. Garbage alone is a 422 above.
            $query->whereMonth('start_at', $validated['month'])
                ->whereYear('start_at', $validated['year']);
        }

        // Issue #2146: inclusive Gregorian day window on `start_at` only — the
        // client converts Persian month boundaries once and sends a single
        // request. `whereBetween` keeps `todos_start_at_idx` usable, unlike
        // `whereDate`/`whereYear` which wrap the column. Pair completeness,
        // ordering, the 62-day cap and the conflict with the legacy filters are
        // enforced in TodoIndexRequest.
        if (($range = $request->rangeBounds()) !== null) {
            $query->whereBetween('start_at', [$range['from'], $range['to']]);
        }

        if ($request->filled('is_completed')) {
            $query->where('is_completed', $request->boolean('is_completed'));
        }

        // Issue #894: see UnitController::index(). 422 instead of a silent one-sided
        // clamp; `min()` kept as defence in depth. Validation lives at the top of
        // this method (issue #1750).
        $perPage = min((int) $request->input('per_page', 15), 100);
        $todos = $query->latest()->paginate($perPage);

        return TodoResource::collection($todos);
    }

    public function store(UnitScopedRequest $request): JsonResponse
    {
        // #2192 + #2218: `StrictInteger` keeps the non-numeric 422 and also
        // rejects JSON booleans, which `integer` accepted as `1`.
        // Keep the note above `validate()`: Scramble exports a comment sitting
        // on a rule array as that field's OpenAPI description.
        $validated = $request->validate([
            'title' => 'required|string|min:3|max:255',
            'start_at' => 'required|date',
            'end_at' => 'nullable|date|after_or_equal:start_at',
            'is_completed' => 'boolean',
            'unit_id' => ['nullable', 'bail', new StrictInteger, 'exists:units,id'],
        ]);

        $user = $request->user();

        // Explicit unit_id wins; otherwise the user's primary unit (pivot
        // `is_primary`) — never a person's HR unit, which is not a scope grant
        // (#1830/#2113). With neither, the request is refused below (403)
        // rather than storing a null-unit todo (#249).
        $unitId = $validated['unit_id'] ?? $user->primaryUnit()?->id;

        // #2218 defence in depth: compare ints strictly, so a raw type that
        // ever slips past validation cannot make the loose-match decision.
        if (! $unitId || ! in_array((int) $unitId, array_map('intval', $request->accessibleIds()), true)) {
            return response()->json(['message' => 'Unauthorized to create todo in this unit.'], 403);
        }

        // #2424: the snapshot check above is only a fast path. A concurrent
        // reparent/membership revocation can take the destination unit out of
        // scope (or delete it) before the insert — the old code answered a raw
        // `todos_unit_fk` violation (500) or wrote into an out-of-scope unit.
        // Lock the destination row (UnitReparentService locks the same row),
        // then re-check the fresh uncached scope before creating.
        $actor = $user instanceof User ? $user : null;
        $destinationId = (int) $unitId;

        $result = DB::transaction(function () use ($validated, $actor, $destinationId, $user): Todo|string {
            $lockedUnit = Unit::query()->whereKey($destinationId)->lockForUpdate()->first();
            $freshScope = app(AccessService::class)->freshUncachedAccessibleUnitIds($actor);

            if ($lockedUnit === null || ! in_array($destinationId, array_map('intval', $freshScope), true)) {
                return 'out_of_scope';
            }

            return Todo::create([
                'title' => $validated['title'],
                'start_at' => $validated['start_at'],
                'end_at' => $validated['end_at'] ?? null,
                'is_completed' => $validated['is_completed'] ?? false,
                'unit_id' => $destinationId,
                'user_id' => $user->id,
            ]);
        });

        if ($result === 'out_of_scope') {
            return response()->json(['message' => 'Unauthorized to create todo in this unit.'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => new TodoResource($result->load('unit')),
        ], 201);
    }

    public function show(UnitScopedRequest $request, Todo $todo): JsonResponse
    {
        // Read path: out-of-scope is a generic 404 (#2287).
        if (! $this->isTodoAccessible($request, $todo)) {
            return ApiError::notFound();
        }

        return response()->json([
            'success' => true,
            'data' => new TodoResource($todo->load('unit')),
        ]);
    }

    public function update(UnitScopedRequest $request, Todo $todo): JsonResponse
    {
        if (! $this->isTodoAccessible($request, $todo)) {
            return response()->json(['message' => 'Unauthorized to update this todo.'], 403);
        }

        $validated = $request->validate([
            'title' => 'sometimes|required|string|min:3|max:255',
            'start_at' => 'sometimes|required|date',
            'end_at' => 'nullable|date|after_or_equal:start_at',
            'is_completed' => 'boolean',
        ]);

        // #1659: `after_or_equal:start_at` only compares two SUBMITTED values.
        // When `start_at` is absent the rule degrades to `compare($endTs, null, '>=')`
        // — i.e. it always passes — so a partial update can write an inverted
        // range. #2297: the effective pair must be resolved from the FRESH row
        // under a row lock inside the write transaction; reading the route-bound
        // model let two concurrent partial updates each pass against the same
        // stale counterpart and commit an inverted range together.
        $result = DB::transaction(function () use ($todo, $validated, $request): Todo|string {
            $locked = Todo::query()->whereKey($todo->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return 'missing';
            }

            // #2424: the pre-lock snapshot check is only a fast path. Re-check
            // the null-unit/scope contract on the LOCKED row with a fresh
            // uncached scope, so a concurrent unit move (web edit #2345), unit
            // reparent or membership revocation that committed while this
            // request waited is seen before any write.
            $freshScope = app(AccessService::class)->freshUncachedAccessibleUnitIds($request->user());

            if (! $this->isLockedTodoAccessible($locked, $freshScope, (int) $request->user()->id)) {
                return 'out_of_scope';
            }

            if (array_key_exists('start_at', $validated) || array_key_exists('end_at', $validated)) {
                $start = array_key_exists('start_at', $validated)
                    ? Carbon::parse($validated['start_at'])
                    : $locked->start_at;

                // An explicit null means "clear the end", not "compare against it".
                $end = array_key_exists('end_at', $validated)
                    ? ($validated['end_at'] === null ? null : Carbon::parse($validated['end_at']))
                    : $locked->end_at;

                if ($start !== null && $end !== null && $end->lt($start)) {
                    return 'invalid_range';
                }
            }

            // A title-only update does not touch or revalidate stored dates.
            $locked->update($validated);

            return $locked;
        });

        if ($result === 'out_of_scope') {
            return response()->json(['message' => 'Unauthorized to update this todo.'], 403);
        }

        if ($result === 'missing') {
            return response()->json(['message' => 'Todo no longer exists.'], 422);
        }

        if ($result === 'invalid_range') {
            return response()->json([
                'message' => 'The end date must be after or equal to the start date.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => new TodoResource($result->load('unit')),
        ]);
    }

    public function destroy(UnitScopedRequest $request, Todo $todo): JsonResponse
    {
        if (! $this->isTodoAccessible($request, $todo)) {
            return response()->json(['message' => 'Unauthorized to delete this todo.'], 403);
        }

        // #2424: lock the row and re-check the fresh scope before deleting —
        // the pre-lock snapshot can be stale after a unit move, reparent or
        // membership revocation. A row deleted while we waited keeps the
        // existing idempotent success response (it is already gone).
        $result = DB::transaction(function () use ($request, $todo): string {
            $locked = Todo::query()->whereKey($todo->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return 'missing';
            }

            $freshScope = app(AccessService::class)->freshUncachedAccessibleUnitIds($request->user());

            if (! $this->isLockedTodoAccessible($locked, $freshScope, (int) $request->user()->id)) {
                return 'out_of_scope';
            }

            $locked->delete();

            return 'deleted';
        });

        if ($result === 'out_of_scope') {
            return response()->json(['message' => 'Unauthorized to delete this todo.'], 403);
        }

        return response()->json([
            'success' => true,
            'message' => 'Todo deleted successfully',
        ]);
    }

    public function toggleComplete(UnitScopedRequest $request, Todo $todo): JsonResponse
    {
        if (! $this->isTodoAccessible($request, $todo)) {
            return response()->json(['message' => 'Unauthorized to modify this todo.'], 403);
        }

        // #1634: read-then-write lost updates — two concurrent toggles read the
        // same value and both write its inverse, so one toggle vanishes. Same
        // shape as TicketController::atomicTransition() (#1608): lock the row,
        // derive the new value from the LOCKED read, write inside the same
        // transaction. The write goes through the model so `Todo::updated` still
        // fires (AppServiceProvider invalidates report_todos + dashboard).
        //
        // #2424: the locked read also carries `unit_id`/`user_id`, so the
        // null-unit/scope contract is re-checked against the fresh uncached
        // scope on the locked row, not the pre-lock route-bound snapshot.
        $toggled = DB::transaction(function () use ($request, $todo): string {
            $rows = DB::select(
                'SELECT id, is_completed, unit_id, user_id FROM todos WHERE id = ? FOR UPDATE',
                [$todo->id],
            );

            if ($rows === []) {
                return 'missing';
            }

            $locked = $rows[0];
            $freshScope = app(AccessService::class)->freshUncachedAccessibleUnitIds($request->user());

            if (! $this->isLockedTodoAccessible($locked, $freshScope, (int) $request->user()->id)) {
                return 'out_of_scope';
            }

            $todo->update(['is_completed' => ! (bool) $locked->is_completed]);

            return 'ok';
        });

        if ($toggled === 'out_of_scope') {
            return response()->json(['message' => 'Unauthorized to modify this todo.'], 403);
        }

        if ($toggled === 'missing') {
            return response()->json(['message' => 'Todo no longer exists.'], 422);
        }

        return response()->json([
            'success' => true,
            'data' => new TodoResource($todo->load('unit')),
        ]);
    }

    /**
     * #2424: the null-unit/unit-scope contract evaluated on the row a write
     * has just locked — never on the route-bound snapshot that passed the
     * pre-flight gate. Mirrors `Todo::scopeAccessibleTo()`: a null-unit row
     * belongs to its creator, any other row needs its `unit_id` in the fresh
     * uncached scope. Strict int comparison throughout; an empty scope fails
     * closed.
     *
     * @param  array<int, int>  $freshScope
     */
    private function isLockedTodoAccessible(Todo|\stdClass $locked, array $freshScope, int $actorId): bool
    {
        $unitId = $locked->unit_id ?? null;

        if ($unitId === null) {
            return (int) ($locked->user_id ?? 0) === $actorId;
        }

        return in_array((int) $unitId, array_map('intval', $freshScope), true);
    }

    /**
     * Null-unit contract (#838): a null-unit todo belongs to its creator —
     * the same rule the Livewire component enforces, so UI and API agree
     * row-for-row. Delegates to the shared scope so the single-row and list
     * predicates cannot drift apart again (#917).
     */
    private function isTodoAccessible(UnitScopedRequest $request, Todo $todo): bool
    {
        return Todo::accessibleTo($request->accessibleIds(), $request->user()->id)
            ->whereKey($todo->id)
            ->exists();
    }
}
