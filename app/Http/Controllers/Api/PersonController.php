<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\UnitWriteScopeException;
use App\Http\Controllers\Controller;
use App\Http\Requests\UnitScopedRequest;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Rules\PerPage;
use App\Rules\StrictInteger;
use App\Services\AccessService;
use App\Services\PersonDeletionOutcome;
use App\Services\PersonService;
use App\Services\PersonUpdateOutcome;
use App\Support\ApiError;
use App\Support\PersonRules;
use App\Traits\PersianNormalizer;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class PersonController extends Controller
{
    use PersianNormalizer;

    /**
     * Issue #1880: explicit allowlist for every Person payload this controller
     * returns (index/show/update). The four `*_folded` search columns are
     * generated (`2026_11_14_000001_...`) and internal to query-time folding —
     * never part of the API contract. Same convention as
     * HrStatsController::personColumns() (#1802) and
     * ActorLabel::eagerLoadActor() (#1689, #2144), which chose a select
     * allowlist over a model `$hidden` for exactly these columns.
     *
     * FK columns are MANDATORY here: a select without them silently nulls the
     * eager-loaded relations (#1689). A new legitimate persons column must be
     * added here — `PersonApiTest::test_person_column_allowlist_matches_...`
     * fails until it is.
     *
     * @var list<string>
     */
    public const PERSON_COLUMNS = [
        'id', 'n_code', 'f_name', 'l_name',
        't_id', 'e_id', 's_id', 'r_id', 'u_id',
        'phone', 'birth_date', 'hire_date', 'status',
        'created_at', 'updated_at',
    ];

    /**
     * @response array{data: list<Person>, links: array{first: string, last: string, prev: string|null, next: string|null}, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    #[QueryParameter('per_page', type: 'integer', description: 'Number of results per page (1-100). Defaults to 20.', default: 20, infer: false)]
    public function index(UnitScopedRequest $request): JsonResponse
    {
        // Issue #1777: `search[]=x` used to blow up inside foldedTerm()
        // and `sort_dir[]=x` inside strtolower() (TypeError), while `unit_id=abc`
        // and `semat_id=abc` raised 22P02 — all 500s. `sort_by` stays unvalidated
        // on purpose: an unknown value already falls back to `n_code` and never
        // reaches orderBy(), so rejecting it would be a contract change.
        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string'],
            'unit_id' => ['sometimes', 'nullable', 'integer'],
            'semat_id' => ['sometimes', 'nullable', 'integer'],
            'sort_dir' => ['sometimes', 'nullable', 'string'],
        ]);

        $accessibleIds = $request->accessibleIds();

        $query = Person::query()
            ->select(self::PERSON_COLUMNS)
            ->whereIn('u_id', $accessibleIds)
            ->with(['unit:id,name', 'semat:id,name', 'tahsil:id,name', 'estekhdam:id,name', 'radif:id,name']);

        if ($request->filled('search')) {
            // #1963: the same three arms as PersonsExportController::applySearch()
            // — the stored folded columns (#1482), never the raw f_name/l_name.
            // PostgreSQL maintains the generated columns on every write path,
            // including the ones that bypass the model's saving hook (#815), so
            // a row whose name kept its Arabic yeh/kaf is still found. The term
            // is folded with the same helper the export uses; it is byte-equal
            // to normalizeForQuery(), the folded spelling is the point.
            $term = self::foldedTerm((string) $validated['search']);

            $query->where(function ($q) use ($term) {
                $q->where('n_code', 'LIKE', "%{$term}%")
                    ->orWhere('full_name_folded', 'LIKE', "%{$term}%")
                    ->orWhere('full_name_rev_folded', 'LIKE', "%{$term}%");
            });
        }

        if ($request->filled('unit_id')) {
            $query->where('u_id', $validated['unit_id']);
        }

        if ($request->filled('semat_id')) {
            $query->where('s_id', $validated['semat_id']);
        }

        $allowedSortColumns = ['n_code', 'f_name', 'l_name', 'created_at', 'u_id', 's_id', 't_id', 'e_id', 'r_id'];
        $sortBy = $request->get('sort_by', 'n_code');
        if (! in_array($sortBy, $allowedSortColumns)) {
            $sortBy = 'n_code';
        }

        $sortDir = strtolower((string) ($validated['sort_dir'] ?? 'asc'));
        if (! in_array($sortDir, ['asc', 'desc'])) {
            $sortDir = 'asc';
        }

        $query->orderBy($sortBy, $sortDir);

        // Issue #894: see UnitController::index(). 422 instead of a silent one-sided
        // clamp; `min()` kept as defence in depth.
        $request->validate([
            // T4 (#2211): the same strict contract as tickets/notifications.
            'per_page' => ['sometimes', new StrictInteger, new PerPage(100)],
        ]);
        $perPage = min((int) $request->get('per_page', 20), 100);
        $persons = $query->paginate($perPage)
            // Additive T4 (#2211): links keep the caller's filters and window.
            ->withQueryString();

        return response()->json([
            'data' => $persons->items(),
            'links' => [
                'first' => $persons->url(1),
                'last' => $persons->url($persons->lastPage()),
                'prev' => $persons->previousPageUrl(),
                'next' => $persons->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $persons->currentPage(),
                'last_page' => $persons->lastPage(),
                'per_page' => $persons->perPage(),
                'total' => $persons->total(),
            ],
        ]);
    }

    public function show(UnitScopedRequest $request, Person $person): JsonResponse
    {
        $accessibleIds = $request->accessibleIds();

        // Read path: out-of-scope is a generic 404 (#2287).
        if (! in_array($person->u_id, $accessibleIds)) {
            return ApiError::notFound();
        }

        $data = Person::query()
            ->select(self::PERSON_COLUMNS)
            ->with(['unit:id,name', 'semat:id,name', 'tahsil:id,name', 'estekhdam:id,name', 'radif:id,name'])
            ->whereKey($person->getKey())
            ->firstOrFail();

        return response()->json([
            'data' => $data,
        ]);
    }

    public function store(UnitScopedRequest $request): JsonResponse
    {
        $validated = $request->validate(PersonRules::apiRules());

        $accessibleIds = $request->accessibleIds();

        // #2218 defence in depth: ints, strictly. A raw boolean used to match
        // any non-zero id here even if validation ever let it through.
        if (! in_array((int) $validated['u_id'], array_map('intval', $accessibleIds), true)) {
            return response()->json(['message' => 'Unit not accessible.'], 403);
        }

        // #2400: the snapshot check above is only a fast path. A concurrent
        // reparent can move the destination unit out of scope before the
        // insert; lock the destination row (UnitReparentService locks the same
        // row), then re-check the fresh uncached scope before creating.
        //
        // Issue #1880: deliberately NOT projected. `create()` only carries the
        // submitted attributes, so DB-generated columns (`*_folded`) cannot
        // appear here — verified against the live model. The regression test
        // pins this so a future `->refresh()`/`fresh()` on this path is caught.
        $actor = $request->user();
        $actor = $actor instanceof User ? $actor : null;

        try {
            $person = DB::transaction(function () use ($validated, $actor): Person {
                $unitId = (int) $validated['u_id'];

                $lockedUnit = Unit::query()
                    ->whereKey($unitId)
                    ->lockForUpdate()
                    ->first();

                $freshScope = app(AccessService::class)->freshUncachedAccessibleUnitIds($actor);

                if ($lockedUnit === null || ! in_array($unitId, $freshScope, true)) {
                    throw UnitWriteScopeException::unit($unitId);
                }

                return Person::create($validated);
            });
        } catch (UnitWriteScopeException $e) {
            return response()->json(['message' => $e->apiMessage()], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $person->load(['unit:id,name', 'semat:id,name']),
        ], 201);
    }

    public function update(UnitScopedRequest $request, Person $person): JsonResponse
    {
        $accessibleIds = $request->accessibleIds();

        if (! in_array($person->u_id, $accessibleIds)) {
            return response()->json(['message' => 'Person not accessible.'], 403);
        }

        // Issue #959: n_code is immutable on the update path. hardwares.n_code
        // has no FK, so a rename would silently orphan every hardware row of
        // this person. Accept the field only when it is unchanged (a
        // full-payload PUT echoes it); any real change is a 422.
        if ($request->filled('n_code') && (string) $request->input('n_code') !== (string) $person->n_code) {
            return response()->json([
                'message' => 'n_code cannot be changed.',
                'errors' => ['n_code' => ['n_code cannot be changed.']],
            ], 422);
        }

        // Issue #532: validate FIRST, then check scope — prevents information
        // disclosure through differential error responses (403 vs 422).
        $validated = $request->validate(PersonRules::apiRules(required: false));

        if (isset($validated['u_id'])
            && ! in_array((int) $validated['u_id'], array_map('intval', $accessibleIds), true)) {
            return response()->json(['message' => 'Unit not accessible.'], 403);
        }

        // #2400: the scope checks above stay as fast paths; the service
        // re-checks the locked row and the destination unit for the same 403s.
        $outcome = app(PersonService::class)->update($person, $validated, $accessibleIds);

        if ($outcome === PersonUpdateOutcome::Deleted) {
            return ApiError::notFound();
        }

        if ($outcome === PersonUpdateOutcome::OutOfScope) {
            return response()->json(['message' => 'Person not accessible.'], 403);
        }

        if ($outcome === PersonUpdateOutcome::NCodeChanged) {
            return response()->json([
                'message' => 'n_code cannot be changed.',
                'errors' => ['n_code' => ['n_code cannot be changed.']],
            ], 422);
        }

        if ($outcome === PersonUpdateOutcome::DestinationOutOfScope) {
            return response()->json(['message' => 'Unit not accessible.'], 403);
        }

        $data = Person::query()
            ->select(self::PERSON_COLUMNS)
            ->with(['unit:id,name', 'semat:id,name'])
            ->whereKey($person->getKey())
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function destroy(UnitScopedRequest $request, Person $person): JsonResponse
    {
        $accessibleIds = $request->accessibleIds();

        if (! in_array($person->u_id, $accessibleIds)) {
            return response()->json(['message' => 'Person not accessible.'], 403);
        }

        // #959/#2274: hardwares.n_code has no FK, so the guard and the delete
        // must run under the person row lock in PersonService — otherwise a
        // concurrent hardware create/update commits between them and leaves an
        // orphan row. The route scope check above stays as the fast path; the
        // service re-checks scope, hardware and linked users under the lock.
        try {
            $outcome = app(PersonService::class)->delete($person, $accessibleIds);
        } catch (QueryException $e) {
            // Issue #1720: an account can be created between the locked
            // User::withTrashed() check and the DELETE; users.n_code is a
            // RESTRICT FK, so the database refuses the delete (SQLSTATE 23503).
            // Mirror UnitController: 422 with the same reason, never a 500.
            // Any other database error (deadlock 40P01, lock timeout, dropped
            // connection) is infrastructure, not "a user account is linked" —
            // rethrow so it surfaces as a 500 / retry instead of a misleading 422.
            if (($e->errorInfo[0] ?? (string) $e->getCode()) !== '23503') {
                throw $e;
            }

            report($e);

            return response()->json([
                'message' => 'Cannot delete person: a user account is linked to this n_code (deactivated accounts included).',
            ], 422);
        }

        if ($outcome === PersonDeletionOutcome::OutOfScope) {
            return response()->json(['message' => 'Person not accessible.'], 403);
        }

        if ($outcome === PersonDeletionOutcome::HardwareExists) {
            return response()->json([
                'message' => 'Cannot delete person: hardware records exist for this n_code.',
            ], 422);
        }

        if ($outcome === PersonDeletionOutcome::UserLinked) {
            return response()->json([
                'message' => 'Cannot delete person: a user account is linked to this n_code (deactivated accounts included).',
            ], 422);
        }

        return response()->json(['success' => true]);
    }
}
