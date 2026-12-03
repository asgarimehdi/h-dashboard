<?php

namespace Tests\Feature;

use App\Support\ImportStatus;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * #1981: the claim value is the per-dispatch token, so release must be a
 * compare-and-delete. A stale job (whose claim already expired) must never
 * free the claim a newer dispatch took in the meantime.
 *
 * Note on regressions: the stale-token test and the null-token test fail
 * against the old token-blind `release()`. The matching-token test passes
 * against the old code too — it is a regression guard for the new
 * implementation, not a reproduction of the bug.
 *
 * No RefreshDatabase: this exercises the cache only. `Tests\TestCase::setUp()`
 * flushes the cache and `phpunit.xml` forces `CACHE_STORE=array`.
 */
class ImportStatusTest extends TestCase
{
    public function test_release_with_a_stale_token_keeps_the_newer_claim(): void
    {
        $userId = 4242;
        $stale = '4242-stale';
        $fresh = '4242-fresh';

        $this->assertTrue(ImportStatus::claim($userId, $stale));

        // Simulate the old claim expiring before a newer dispatch takes it.
        Cache::forget(ImportStatus::claimKey($userId));

        $this->assertTrue(ImportStatus::claim($userId, $fresh));

        ImportStatus::release($userId, $stale);

        $this->assertSame($fresh, Cache::get(ImportStatus::claimKey($userId)));
        $this->assertFalse(ImportStatus::claim($userId, '4242-third'));
    }

    public function test_release_with_the_matching_token_frees_the_slot(): void
    {
        $userId = 4243;
        $token = '4243-owner';

        $this->assertTrue(ImportStatus::claim($userId, $token));

        ImportStatus::release($userId, $token);

        $this->assertNull(Cache::get(ImportStatus::claimKey($userId)));
        $this->assertTrue(ImportStatus::claim($userId, '4243-next'));
    }

    public function test_release_without_a_token_does_not_free_the_slot(): void
    {
        $userId = 4244;
        $token = '4244-owner';

        $this->assertTrue(ImportStatus::claim($userId, $token));

        ImportStatus::release($userId);

        $this->assertSame($token, Cache::get(ImportStatus::claimKey($userId)));
        $this->assertFalse(ImportStatus::claim($userId, '4244-next'));
    }

    /**
     * #2063: the wizard's unknown-status message asks whether the dispatch
     * token still owns the claim. Read-only: it must not extend or free the
     * slot, and it must never match another token.
     */
    public function test_claim_held_by_matches_only_the_owning_token(): void
    {
        $userId = 4245;
        $token = '4245-owner';

        $this->assertFalse(ImportStatus::claimHeldBy($userId, $token));

        $this->assertTrue(ImportStatus::claim($userId, $token));
        $this->assertTrue(ImportStatus::claimHeldBy($userId, $token));
        $this->assertFalse(ImportStatus::claimHeldBy($userId, '4245-other'));
        // Read-only: asking did not release the slot.
        $this->assertSame($token, Cache::get(ImportStatus::claimKey($userId)));

        ImportStatus::release($userId, $token);
        $this->assertFalse(ImportStatus::claimHeldBy($userId, $token));
    }

    /**
     * #2078: a published result says the rows are committed. The browser
     * needs that distinction for the post-commit warning path.
     */
    public function test_publish_marks_the_result_as_committed(): void
    {
        $userId = 4246;
        $token = '4246-done';

        ImportStatus::publish($userId, $token, [
            'created' => 2,
            'updated' => 1,
            'skipped' => 3,
            'errors' => [],
        ]);

        $result = ImportStatus::read($userId, $token);

        $this->assertNotNull($result);
        $this->assertSame('done', $result['state']);
        $this->assertTrue($result['committed']);
        $this->assertSame([], $result['warnings']);
    }

    /**
     * #2078 (owner decision): `failed()` may run after the commit — a
     * post-commit side effect, or a worker that died late. It must never
     * rewrite the committed success the browser is already polling.
     */
    public function test_publish_failure_never_overwrites_a_committed_result(): void
    {
        $userId = 4247;
        $token = '4247-done';

        ImportStatus::publish($userId, $token, [
            'created' => 4,
            'updated' => 0,
            'skipped' => 0,
            'errors' => [],
        ]);

        ImportStatus::publishFailure($userId, $token, 'cleanup failed after commit');

        $result = ImportStatus::read($userId, $token);

        $this->assertNotNull($result);
        $this->assertSame('done', $result['state']);
        $this->assertTrue($result['committed']);
        $this->assertSame(4, $result['created']);
        $this->assertArrayNotHasKey('error', $result);
    }

    /**
     * #2078: post-commit warnings are attached to the success, and can never
     * turn a failed result into a success.
     */
    public function test_publish_warnings_only_attaches_to_a_committed_result(): void
    {
        $userId = 4248;
        $doneToken = '4248-done';
        $failedToken = '4248-failed';

        ImportStatus::publish($userId, $doneToken, [
            'created' => 1,
            'updated' => 0,
            'skipped' => 0,
            'errors' => [],
        ]);
        ImportStatus::publishWarnings($userId, $doneToken, ['فایل موقت پاک نشد.']);
        ImportStatus::publishWarnings($userId, $doneToken, ['قفل ایمپورت آزاد نشد.']);

        $done = ImportStatus::read($userId, $doneToken);
        $this->assertSame(
            ['فایل موقت پاک نشد.', 'قفل ایمپورت آزاد نشد.'],
            $done['warnings'] ?? null
        );

        ImportStatus::publishFailure($userId, $failedToken, 'boom');
        ImportStatus::publishWarnings($userId, $failedToken, ['نباید اضافه شود.']);

        $failed = ImportStatus::read($userId, $failedToken);
        $this->assertSame('failed', $failed['state']);
        $this->assertArrayNotHasKey('warnings', $failed);
    }
}
