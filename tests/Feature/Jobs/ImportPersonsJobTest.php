<?php

namespace Tests\Feature\Jobs;

use App\Jobs\ImportPersonsJob;
use App\Models\Person;
use App\Models\Unit;
use App\Support\ImportStatus;
use Database\Seeders\PermissionSeeder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

class ImportPersonsJobTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
        Storage::fake('local');
    }

    private function personsCsv(string $nCode, int $unitId, string $firstName = 'علی'): string
    {
        return "n_code\tf_name\tl_name\tt_id\te_id\ts_id\tr_id\tu_id\n"
            ."{$nCode}\t{$firstName}\tرضایی\t1\t1\t1\t1\t{$unitId}\n";
    }

    public function test_job_is_queued_with_the_locked_payload(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        Queue::fake();

        $file = UploadedFile::fake()->createWithContent(
            'persons.csv',
            $this->personsCsv('9000000099', $unit->id)
        );

        Livewire::test('kargozini.import-persons.import-persons')
            ->set('file', $file)
            ->call('importPreview')
            ->call('confirmImport')
            ->assertSet('showPreview', false)
            ->assertSet('importResults', null);

        Queue::assertPushed(ImportPersonsJob::class, function (ImportPersonsJob $job) use ($user, $unit) {
            return $job->compareKey === 'n_code'
                && $job->selectedActions === ['row_2' => 'create']
                && $job->accessibleUnitIds === [$unit->id]
                && $job->userId === $user->id
                && Storage::disk('local')->exists($job->path);
        });
    }

    public function test_job_imports_the_stored_file_and_deletes_it(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        Storage::disk('local')->put('imports/persons.csv', $this->personsCsv('9000000100', $unit->id));

        (new ImportPersonsJob(
            path: 'imports/persons.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
        ))->handle();

        $this->assertDatabaseHas('persons', ['n_code' => '9000000100', 'u_id' => $unit->id]);
        Storage::disk('local')->assertMissing('imports/persons.csv');
    }

    public function test_job_does_not_write_persons_outside_the_captured_scope(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        $otherUnit = Unit::factory()->create();

        Storage::disk('local')->put('imports/other-persons.csv', $this->personsCsv('9000000101', $otherUnit->id));

        (new ImportPersonsJob(
            path: 'imports/other-persons.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
        ))->handle();

        $this->assertDatabaseMissing('persons', ['n_code' => '9000000101']);
    }

    /**
     * #1639: the permission was held at dispatch time but revoked before the
     * worker ran. The job must refuse the stale snapshot instead of writing.
     */
    public function test_job_aborts_when_the_actor_lost_the_permission(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        $token = 'revoked-token';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        Storage::disk('local')->put('imports/revoked-persons.csv', $this->personsCsv('9000000110', $unit->id));

        Log::spy();

        $user->revokePermissionTo('manage_personnel');

        (new ImportPersonsJob(
            path: 'imports/revoked-persons.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
            statusToken: $token,
        ))->handle();

        $this->assertDatabaseMissing('persons', ['n_code' => '9000000110']);
        Storage::disk('local')->assertMissing('imports/revoked-persons.csv');

        $result = ImportStatus::read($user->id, $token);
        $this->assertNotNull($result);
        $this->assertSame('failed', $result['state']);
        $this->assertStringContainsString('مجوز', (string) $result['error']);

        $this->assertTrue(ImportStatus::claim($user->id, 'next-token'));

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context) => ($context['reason'] ?? null) === 'permission_revoked');
    }

    /**
     * #1639: the actor lost the unit between dispatch and execution. The sheet
     * row belongs to that unit, so only the re-check can stop the write.
     */
    public function test_job_aborts_when_the_actor_lost_the_unit(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        $token = 'lost-unit-token';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        Storage::disk('local')->put('imports/lost-unit-persons.csv', $this->personsCsv('9000000111', $unit->id));

        Log::spy();

        // Detaching the pivot alone is not enough: AccessService falls back to
        // the person's HR unit, so move it too. The test session still holds
        // `current_unit_id = $unit`, which pins the session-free resolution.
        $otherUnit = Unit::factory()->create();
        $user->units()->detach($unit->id);
        $user->person->update(['u_id' => $otherUnit->id]);

        (new ImportPersonsJob(
            path: 'imports/lost-unit-persons.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
            statusToken: $token,
        ))->handle();

        $this->assertDatabaseMissing('persons', ['n_code' => '9000000111']);
        Storage::disk('local')->assertMissing('imports/lost-unit-persons.csv');

        $result = ImportStatus::read($user->id, $token);
        $this->assertNotNull($result);
        $this->assertSame('failed', $result['state']);
        $this->assertTrue(ImportStatus::claim($user->id, 'next-token'));

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context) => ($context['reason'] ?? null) === 'scope_empty');
    }

    /**
     * #1639: a deleted actor must not keep writing through a queued job.
     */
    public function test_job_aborts_when_the_actor_was_deleted(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        $token = 'deleted-token';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        Storage::disk('local')->put('imports/deleted-persons.csv', $this->personsCsv('9000000112', $unit->id));

        Log::spy();

        $user->delete();

        (new ImportPersonsJob(
            path: 'imports/deleted-persons.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
            statusToken: $token,
        ))->handle();

        $this->assertDatabaseMissing('persons', ['n_code' => '9000000112']);
        Storage::disk('local')->assertMissing('imports/deleted-persons.csv');

        $result = ImportStatus::read($user->id, $token);
        $this->assertNotNull($result);
        $this->assertSame('failed', $result['state']);
        $this->assertTrue(ImportStatus::claim($user->id, 'next-token'));

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context) => ($context['reason'] ?? null) === 'user_missing');
    }

    /**
     * #1639: the captured scope was confirmed for two units, one is removed
     * before the worker runs. A partial write would silently skip half of the
     * confirmed diff, so the job refuses the whole sheet.
     */
    public function test_job_aborts_when_the_captured_scope_is_narrowed(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        $secondUnit = Unit::factory()->create();
        $user->units()->attach($secondUnit->id, ['role' => 'staff', 'is_primary' => false]);

        $token = 'narrowed-token';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        Storage::disk('local')->put('imports/narrowed-persons.csv', $this->personsCsv('9000000113', $secondUnit->id));

        Log::spy();

        $user->units()->detach($secondUnit->id);

        (new ImportPersonsJob(
            path: 'imports/narrowed-persons.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id, $secondUnit->id],
            userId: $user->id,
            statusToken: $token,
        ))->handle();

        $this->assertDatabaseMissing('persons', ['n_code' => '9000000113']);
        Storage::disk('local')->assertMissing('imports/narrowed-persons.csv');

        $result = ImportStatus::read($user->id, $token);
        $this->assertNotNull($result);
        $this->assertSame('failed', $result['state']);
        $this->assertTrue(ImportStatus::claim($user->id, 'next-token'));

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context) => ($context['reason'] ?? null) === 'scope_narrowed');
    }

    /**
     * #1639: the captured scope is only ever intersected, never replaced — a
     * user whose current scope is broader than the snapshot still runs for the
     * units the sheet was confirmed for.
     */
    public function test_job_still_runs_when_the_actor_scope_is_broader_than_the_capture(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        $secondUnit = Unit::factory()->create();
        $user->units()->attach($secondUnit->id, ['role' => 'staff', 'is_primary' => false]);

        Storage::disk('local')->put('imports/broader-persons.csv', $this->personsCsv('9000000114', $unit->id));

        (new ImportPersonsJob(
            path: 'imports/broader-persons.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
        ))->handle();

        $this->assertDatabaseHas('persons', ['n_code' => '9000000114', 'u_id' => $unit->id]);
        Storage::disk('local')->assertMissing('imports/broader-persons.csv');
    }

    /**
     * #1972 / #1830: the person's HR unit is not an access grant — `user_units`
     * membership is the sole source of scope. A worker whose actor has no pivot
     * row must refuse the sheet instead of writing into the HR unit, even
     * though the test session still holds the dispatch-time `current_unit_id`.
     */
    public function test_job_aborts_when_the_only_unit_link_is_the_person_hr_unit(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        $token = 'hr-only-token';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        Storage::disk('local')->put('imports/hr-only-persons.csv', $this->personsCsv('9000000116', $unit->id));

        Log::spy();

        $user->units()->detach($unit->id);

        (new ImportPersonsJob(
            path: 'imports/hr-only-persons.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
            statusToken: $token,
        ))->handle();

        $this->assertDatabaseMissing('persons', ['n_code' => '9000000116']);
        Storage::disk('local')->assertMissing('imports/hr-only-persons.csv');

        $result = ImportStatus::read($user->id, $token);
        $this->assertNotNull($result);
        $this->assertSame('failed', $result['state']);
        $this->assertTrue(ImportStatus::claim($user->id, 'next-token'));

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context) => ($context['reason'] ?? null) === 'scope_empty');
    }

    /**
     * #1639: `userId === null` fails closed — there is no actor to authorize,
     * so nothing is written and there is no claim/token to publish to.
     */
    public function test_job_aborts_without_an_actor(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        Storage::disk('local')->put('imports/no-actor-persons.csv', $this->personsCsv('9000000115', $unit->id));

        Log::spy();

        (new ImportPersonsJob(
            path: 'imports/no-actor-persons.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: null,
        ))->handle();

        $this->assertDatabaseMissing('persons', ['n_code' => '9000000115']);
        Storage::disk('local')->assertMissing('imports/no-actor-persons.csv');

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context) => ($context['reason'] ?? null) === 'user_missing');
    }

    public function test_job_declares_sync_safe_queue_contract(): void
    {
        $job = new ImportPersonsJob('imports/x.csv', 'n_code', [], []);

        $this->assertInstanceOf(ShouldQueue::class, $job);
        $this->assertSame(1, $job->tries);
        $this->assertGreaterThanOrEqual(300, $job->timeout);
    }

    public function test_failed_logs_the_error(): void
    {
        Log::spy();

        $job = new ImportPersonsJob('imports/x.csv', 'n_code', [], [], userId: 9);
        $job->failed(new \RuntimeException('boom'));

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(fn (string $message, array $context) => str_contains($message, 'ImportPersonsJob')
                && ($context['user_id'] ?? null) === 9);
    }

    /**
     * #1759: a failed run keeps the sheet — it is the only record of which rows
     * were in it. `imports:prune-sheets` sweeps it after the retention window,
     * so keeping it is not a leak.
     */
    public function test_failed_keeps_the_stored_upload_for_diagnosis(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $token = 'kept-persons-token';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        Storage::disk('local')->put('imports/kept-persons.csv', $this->personsCsv('9000000130', $unit->id));

        (new ImportPersonsJob(
            path: 'imports/kept-persons.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [],
            userId: $user->id,
            statusToken: $token,
        ))->failed(new \RuntimeException('boom'));

        Storage::disk('local')->assertExists('imports/kept-persons.csv');

        $result = ImportStatus::read($user->id, $token);
        $this->assertSame('failed', $result['state']);
        $this->assertStringContainsString('boom', (string) $result['error']);
        $this->assertStringContainsString('آپلود دوبارهٔ همین فایل امن است', (string) $result['error']);
        $this->assertTrue(ImportStatus::claim($user->id, 'next-token'));
    }

    /**
     * #1697: a non-numeric lookup id used to parse to `0`, pass the preview,
     * and then abort the whole queued import with a foreign-key violation
     * (`tries = 1`, so nothing else was ever written).
     */
    public function test_job_imports_the_rest_of_the_sheet_when_one_lookup_id_is_invalid(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        Storage::disk('local')->put('imports/mixed-persons.csv',
            "n_code\tf_name\tl_name\tt_id\te_id\ts_id\tr_id\tu_id\n"
            ."9000000120\tعلی\tرضایی\tabc\t1\t1\t1\t{$unit->id}\n"
            ."9000000121\tحسن\tکریمی\t1\t1\t1\t1\t{$unit->id}\n"
        );

        (new ImportPersonsJob(
            path: 'imports/mixed-persons.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create', 'row_3' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
        ))->handle();

        $this->assertDatabaseHas('persons', ['n_code' => '9000000121', 'u_id' => $unit->id, 't_id' => 1]);
        $this->assertDatabaseMissing('persons', ['n_code' => '9000000120']);
        $this->assertSame(
            1,
            Person::query()->whereIn('n_code', ['9000000120', '9000000121'])->count()
        );
        Storage::disk('local')->assertMissing('imports/mixed-persons.csv');
    }

    /**
     * #2078: once `Excel::import()` returns the rows are committed. A failure
     * in a post-commit side effect (here, deleting the stored sheet) must not
     * turn the published result into a failure — the browser would say the
     * import failed while the rows are already visible.
     */
    public function test_a_post_commit_cleanup_failure_keeps_the_committed_success(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        $token = 'post-commit-cleanup';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        Storage::disk('local')->put(
            'imports/post-commit-cleanup.csv',
            $this->personsCsv('9000000140', $unit->id)
        );

        $this->failStoredSheetDeletion();

        Log::spy();

        (new ImportPersonsJob(
            path: 'imports/post-commit-cleanup.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
            statusToken: $token,
        ))->handle();

        $this->assertDatabaseHas('persons', ['n_code' => '9000000140', 'u_id' => $unit->id]);

        $result = ImportStatus::read($user->id, $token);
        $this->assertNotNull($result);
        $this->assertSame('done', $result['state']);
        $this->assertTrue($result['committed']);
        $this->assertSame(1, $result['created']);
        $this->assertNotEmpty($result['warnings'] ?? []);
        $this->assertTrue(ImportStatus::claim($user->id, 'next-token'));

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context) => str_contains($message, 'post-commit sheet cleanup failed'));
    }

    /**
     * #2108: the durable run row is written inside the sheet transaction, so
     * its existence is proof that the rows committed.
     */
    public function test_a_committed_run_is_recorded_inside_the_sheet_transaction(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        $token = 'run-row-token';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        Storage::disk('local')->put('imports/run-row.csv', $this->personsCsv('9000000150', $unit->id));

        (new ImportPersonsJob(
            path: 'imports/run-row.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
            statusToken: $token,
        ))->handle();

        $run = DB::table('import_runs')->where('token', $token)->first();

        $this->assertNotNull($run, 'a committed import must leave a durable run row');
        $this->assertSame($user->id, (int) $run->user_id);
        $this->assertSame('persons', $run->entity);
        $this->assertSame('imports/run-row.csv', $run->path);
        $this->assertSame(1, (int) $run->created);
        $this->assertNotNull($run->committed_at);
        $this->assertNotNull($run->published_at);
    }

    /**
     * #2108: a worker can die after the sheet commits but before the result is
     * published. `failed()` must read the durable run row and report the stored
     * success instead of the queue's "attempted too many times" failure.
     */
    public function test_a_worker_that_died_before_publishing_reports_the_stored_success(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        $token = 'worker-death-token';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        Storage::disk('local')->put(
            'imports/worker-death.csv',
            $this->personsCsv('9000000151', $unit->id)
        );

        $job = new ImportPersonsJob(
            path: 'imports/worker-death.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
            statusToken: $token,
        );

        $job->handle();

        // Simulate the worker dying between the sheet commit and the publish:
        // the run row exists, but the volatile result and its publish stamp do not.
        Cache::forget(ImportStatus::key($user->id, $token));
        DB::table('import_runs')->where('token', $token)->update(['published_at' => null]);

        $job->failed(new MaxAttemptsExceededException('ImportPersonsJob has been attempted too many times.'));

        $result = ImportStatus::read($user->id, $token);

        $this->assertNotNull($result, 'the durable run must be republished');
        $this->assertSame('done', $result['state']);
        $this->assertTrue($result['committed']);
        $this->assertSame(1, $result['created']);
        $this->assertArrayNotHasKey('error', $result);
        $this->assertNotNull(
            DB::table('import_runs')->where('token', $token)->value('published_at'),
            'republishing must stamp published_at'
        );
    }

    /**
     * #2108: the Person counterpart of the hardware atomicity guard. A rolled
     * back sheet must leave no "committed" run row behind.
     */
    public function test_a_rolled_back_sheet_leaves_no_run_row(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        $token = 'rolled-back-token';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        Storage::disk('local')->put(
            'imports/rolled-back.csv',
            $this->personsCsv('9000000152', $unit->id)
        );

        DB::connection()->beforeExecuting(function (string $query): void {
            if (preg_match('/^insert\s+into\s+"?persons"?/i', $query)) {
                throw new \RuntimeException('forced person insert failure');
            }
        });

        $job = new ImportPersonsJob(
            path: 'imports/rolled-back.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
            statusToken: $token,
        );

        try {
            $job->handle();
            $this->fail('the forced person insert failure must surface');
        } catch (\RuntimeException $exception) {
            $this->assertSame('forced person insert failure', $exception->getMessage());
        }

        $this->assertDatabaseMissing('persons', ['n_code' => '9000000152']);
        $this->assertDatabaseMissing('import_runs', ['token' => $token]);
    }

    /**
     * #2078: the Person counterpart of the hardware atomicity guard. The whole
     * sheet is one transaction (`excel.transactions.handler = db`), so a
     * failure in `afterFlush()` (the primary-unit sync) must roll the person
     * update back. The job then reports a non-committed failure with the
     * re-upload hint from the owner decision.
     */
    public function test_person_import_rolls_back_the_sheet_when_the_primary_unit_sync_fails(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        $target = Unit::factory()->create();
        $user->units()->attach($target->id, ['role' => 'staff', 'is_primary' => false]);

        $person = $user->person;
        $originalName = $person->f_name;
        $originalUnitId = (int) $person->u_id;

        $token = 'primary-sync-failure';
        $this->assertTrue(ImportStatus::claim($user->id, $token));

        Storage::disk('local')->put(
            'imports/primary-sync.csv',
            "n_code\tf_name\tl_name\tt_id\te_id\ts_id\tr_id\tu_id\n"
            ."{$user->n_code}\tنام جدید\t{$person->l_name}\t1\t1\t1\t1\t{$target->id}\n"
        );

        DB::connection()->beforeExecuting(function (string $query): void {
            if (preg_match('/^update\s+"?user_units"?/i', $query)) {
                throw new \RuntimeException('forced primary-unit sync failure');
            }
        });

        $job = new ImportPersonsJob(
            path: 'imports/primary-sync.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'update'],
            accessibleUnitIds: [$unit->id, $target->id],
            userId: $user->id,
            statusToken: $token,
        );

        $failure = null;

        try {
            $job->handle();
        } catch (\Throwable $exception) {
            $failure = $exception;
        }

        $this->assertNotNull($failure, 'the forced primary-unit failure must surface');
        $job->failed($failure);

        // The person update from the sheet was rolled back with the sheet.
        $fresh = $person->fresh();
        $this->assertSame($originalName, $fresh->f_name);
        $this->assertSame($originalUnitId, (int) $fresh->u_id);

        // The pivot was not switched either.
        $this->assertSame(
            $unit->id,
            (int) DB::table('user_units')
                ->where('user_id', $user->id)
                ->where('is_primary', true)
                ->value('unit_id')
        );

        // #1759: a failed run keeps the sheet for diagnosis.
        Storage::disk('local')->assertExists('imports/primary-sync.csv');

        $result = ImportStatus::read($user->id, $token);
        $this->assertNotNull($result);
        $this->assertSame('failed', $result['state']);
        $this->assertFalse($result['committed']);
        $this->assertStringContainsString('forced primary-unit sync failure', (string) $result['error']);
        $this->assertStringContainsString('آپلود دوبارهٔ همین فایل امن است', (string) $result['error']);
        $this->assertTrue(ImportStatus::claim($user->id, 'next-token'));
    }

    public function test_job_bumps_hr_cache_namespaces_exactly_once(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        Cache::flush();

        Storage::disk('local')->put('imports/cache.csv', $this->personsCsv('9000000102', $unit->id));

        (new ImportPersonsJob(
            path: 'imports/cache.csv',
            compareKey: 'n_code',
            selectedActions: ['row_2' => 'create'],
            accessibleUnitIds: [$unit->id],
            userId: $user->id,
        ))->handle();

        // #2456: the job runs inside an explicit transaction, so it bumps the
        // version immediately and again in the after-commit callback (+2).
        $this->assertSame(2, Cache::get('hr_stats_version'));
        $this->assertSame(2, Cache::get('dashboard_version'));
        $this->assertSame(2, Cache::get('maps_version'));
        $this->assertSame(2, Cache::get('gis_version'));
    }
}
