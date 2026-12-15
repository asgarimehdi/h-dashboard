<?php

use App\Support\ContractFixtures\AliasRegistry;
use App\Support\ContractFixtures\RunRegistry;

beforeEach(function () {
    $this->registryPath = sys_get_temp_dir().'/contract-fixtures-'.bin2hex(random_bytes(8));
    $this->runs = new RunRegistry($this->registryPath);
    $this->aliases = new AliasRegistry($this->runs);
});

afterEach(function () {
    if (! isset($this->registryPath) || ! is_dir($this->registryPath)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($this->registryPath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($this->registryPath);
});

it('creates an isolated run with a private manifest', function () {
    $manifest = $this->runs->create();

    expect($manifest['run_id'])->toMatch('/\A[a-f0-9]{32}\z/')
        ->and($manifest['status'])->toBe('preparing')
        ->and($manifest['resources'])->toBe([])
        ->and($manifest['aliases'])->toBe([])
        ->and(decoct(fileperms($this->registryPath.'/'.$manifest['run_id'].'/manifest.json') & 0777))->toBe('600');
});

it('records only explicit resource identities and binds aliases to resources in the same run', function () {
    $manifest = $this->runs->create();
    $runId = $manifest['run_id'];

    $this->runs->recordResource($runId, 'account', 'user-101');
    $this->aliases->register($runId, 'requester', 'account', 'user-101');

    expect($this->aliases->resolve($runId, 'requester', 'account'))
        ->toBe(['type' => 'account', 'id' => 'user-101']);
});

it('rejects duplicate aliases and aliases that point outside the run manifest', function () {
    $manifest = $this->runs->create();
    $runId = $manifest['run_id'];
    $this->runs->recordResource($runId, 'account', 'user-101');

    $this->aliases->register($runId, 'requester', 'account', 'user-101');

    expect(fn () => $this->aliases->register($runId, 'requester', 'account', 'user-101'))
        ->toThrow(RuntimeException::class, 'already registered');

    expect(fn () => $this->aliases->register($runId, 'outsider', 'account', 'user-999'))
        ->toThrow(RuntimeException::class, 'same run');
});

it('rejects aliases with an unexpected resource type', function () {
    $manifest = $this->runs->create();
    $runId = $manifest['run_id'];
    $this->runs->recordResource($runId, 'account', 'user-101');
    $this->aliases->register($runId, 'requester', 'account', 'user-101');

    expect(fn () => $this->aliases->resolve($runId, 'requester', 'unit'))
        ->toThrow(RuntimeException::class, 'expected type [unit]');
});

it('keeps person aliases distinct from account aliases and rejects duplicate or mistyped person aliases', function () {
    $manifest = $this->runs->create();
    $runId = $manifest['run_id'];
    $this->runs->recordRun($runId, [
        ['type' => 'person', 'id' => 'person-7'],
        ['type' => 'account', 'id' => 'user-9'],
    ], [
        'P_U_A' => ['type' => 'person', 'id' => 'person-7'],
        'U_A' => ['type' => 'account', 'id' => 'user-9'],
    ]);

    expect($this->aliases->resolve($runId, 'P_U_A', 'person'))
        ->toBe(['type' => 'person', 'id' => 'person-7'])
        ->and($this->aliases->resolve($runId, 'U_A', 'account'))
        ->toBe(['type' => 'account', 'id' => 'user-9']);
    expect(fn () => $this->aliases->resolve($runId, 'P_U_A', 'account'))
        ->toThrow(RuntimeException::class, 'expected type [account]');

    $secondRun = $this->runs->create();
    $secondRunId = $secondRun['run_id'];
    $this->runs->recordResource($secondRunId, 'person', 'person-7');
    $this->aliases->register($secondRunId, 'P_U_A', 'person', 'person-7');

    expect(fn () => $this->aliases->register($secondRunId, 'P_U_A', 'person', 'person-7'))
        ->toThrow(RuntimeException::class, 'already registered');
    expect(fn () => $this->aliases->register($secondRunId, 'P_OUT', 'person', 'person-999'))
        ->toThrow(RuntimeException::class, 'same run');
    expect(fn () => $this->aliases->resolve($secondRunId, 'P_U_A', 'account'))
        ->toThrow(RuntimeException::class, 'expected type [account]');
});

it('does not allow a run identifier to escape the registry directory', function () {
    expect(fn () => $this->runs->get('../outside'))
        ->toThrow(RuntimeException::class, 'Invalid contract-fixture run ID.');
});

it('enforces explicit run status transitions', function () {
    $manifest = $this->runs->create();
    $runId = $manifest['run_id'];

    $this->runs->markPrepared($runId);
    expect($this->runs->get($runId)['status'])->toBe('prepared');

    expect(fn () => $this->runs->markPrepared($runId))
        ->toThrow(RuntimeException::class, 'Invalid run status transition');

    $this->runs->markCleaning($runId);
    $this->runs->markCleanupFailed($runId);
    $this->runs->markCleaned($runId);

    expect($this->runs->get($runId)['status'])->toBe('cleaned');
});

it('freezes resource and alias registration after preparation', function () {
    $manifest = $this->runs->create();
    $runId = $manifest['run_id'];
    $this->runs->recordResource($runId, 'account', 'user-101');
    $this->runs->markPrepared($runId);

    expect(fn () => $this->runs->recordResource($runId, 'account', 'user-102'))
        ->toThrow(RuntimeException::class, 'only be changed while a run is preparing');

    expect(fn () => $this->aliases->register($runId, 'other', 'account', 'user-101'))
        ->toThrow(RuntimeException::class, 'only be changed while a run is preparing');
});

it('accepts uppercase fixture aliases while keeping manifest targets explicit', function () {
    $manifest = $this->runs->create();
    $runId = $manifest['run_id'];
    $this->runs->recordResource($runId, 'unit', 'unit-7');

    $this->aliases->register($runId, 'UNIT_ROOT', 'unit', 'unit-7');

    expect($this->aliases->resolve($runId, 'UNIT_ROOT', 'unit'))
        ->toBe(['type' => 'unit', 'id' => 'unit-7']);
});

it('records all resources and aliases atomically and rejects aliases outside the batch', function () {
    $manifest = $this->runs->create();
    $runId = $manifest['run_id'];

    expect(fn () => $this->runs->recordRun($runId, [
        ['type' => 'unit', 'id' => 'unit-1'],
    ], [
        'UNIT_ROOT' => ['type' => 'unit', 'id' => 'unit-999'],
    ]))->toThrow(RuntimeException::class, 'same run');

    $afterFailure = $this->runs->get($runId);
    expect($afterFailure['resources'])->toBe([])
        ->and($afterFailure['aliases'])->toBe([]);

    $this->runs->recordRun($runId, [
        ['type' => 'unit', 'id' => 'unit-1'],
        ['type' => 'account', 'id' => 'user-9'],
    ], [
        'UNIT_ROOT' => ['type' => 'unit', 'id' => 'unit-1'],
        'U_A' => ['type' => 'account', 'id' => 'user-9'],
    ]);

    $stored = $this->runs->get($runId);
    expect($stored['resources'])->toBe([
        ['type' => 'unit', 'id' => 'unit-1'],
        ['type' => 'account', 'id' => 'user-9'],
    ])->and($stored['aliases'])->toBe([
        'UNIT_ROOT' => ['type' => 'unit', 'id' => 'unit-1'],
        'U_A' => ['type' => 'account', 'id' => 'user-9'],
    ]);
});

it('marks a preparing run failed and optionally discards staged records', function () {
    $manifest = $this->runs->create();
    $runId = $manifest['run_id'];
    $this->runs->recordRun($runId, [
        ['type' => 'unit', 'id' => 'unit-1'],
    ], [
        'UNIT_ROOT' => ['type' => 'unit', 'id' => 'unit-1'],
    ]);

    $this->runs->markFailed($runId, true, 'before_commit');

    $failed = $this->runs->get($runId);
    expect($failed['status'])->toBe('failed')
        ->and($failed['failure_stage'])->toBe('before_commit')
        ->and($failed['resources'])->toBe([])
        ->and($failed['aliases'])->toBe([]);

    expect(fn () => $this->runs->markFailed($runId))->toThrow(RuntimeException::class, 'Invalid run status transition');
});

it('records cleanup attempts, failure metadata and completion audit fields', function () {
    $manifest = $this->runs->create();
    $runId = $manifest['run_id'];
    $this->runs->recordRun($runId, [
        ['type' => 'unit', 'id' => 'unit-1'],
    ], [
        'UNIT_ROOT' => ['type' => 'unit', 'id' => 'unit-1'],
    ]);
    $this->runs->markPrepared($runId);

    $this->runs->markCleanupStarted($runId, 1);
    $first = $this->runs->get($runId);
    expect($first['status'])->toBe('cleaning')
        ->and($first['cleanup']['attempts'])->toBe(1)
        ->and($first['cleanup']['planned_count'])->toBe(1)
        ->and($first['cleanup']['deleted_count'])->toBe(0)
        ->and($first['cleanup']['completed_at'])->toBeNull()
        ->and($first['cleanup']['started_at'])->toBeString();

    $this->runs->markCleanupFailed($runId, 'before_delete');
    $failed = $this->runs->get($runId);
    expect($failed['status'])->toBe('cleanup_failed')
        ->and($failed['cleanup']['attempts'])->toBe(1)
        ->and($failed['cleanup']['last_failure_stage'])->toBe('before_delete')
        ->and($failed['cleanup']['last_failed_at'])->toBeString();

    $this->runs->markCleanupStarted($runId, 1);
    $second = $this->runs->get($runId);
    expect($second['status'])->toBe('cleaning')
        ->and($second['cleanup']['attempts'])->toBe(2)
        ->and($second['cleanup']['last_failure_stage'])->toBe('before_delete');

    $this->runs->recordCleanupFinalizationFailure($runId, 'after_commit');
    $interrupted = $this->runs->get($runId);
    expect($interrupted['status'])->toBe('cleaning')
        ->and($interrupted['cleanup']['last_failure_stage'])->toBe('after_commit');

    $this->runs->markCleaned($runId, 1);
    $cleaned = $this->runs->get($runId);
    expect($cleaned['status'])->toBe('cleaned')
        ->and($cleaned['cleanup']['deleted_count'])->toBe(1)
        ->and($cleaned['cleanup']['completed_at'])->toBeString();
});

it('holds one cleanup lock per Run while independent Runs never block each other', function () {
    $first = $this->runs->create()['run_id'];
    $second = $this->runs->create()['run_id'];

    $result = $this->runs->withCleanupLock($first, function () use ($first, $second): string {
        expect(fn () => $this->runs->withCleanupLock($first, static fn (): string => 'unreachable'))
            ->toThrow(RuntimeException::class, 'already in progress');

        return $this->runs->withCleanupLock($second, static fn (): string => 'second-run-locked');
    });

    expect($result)->toBe('second-run-locked');
    expect(fn () => $this->runs->withCleanupLock('not-a-run-id', static fn (): string => 'unreachable'))
        ->toThrow(RuntimeException::class, 'Invalid contract-fixture run ID.');
});

it('keeps exact records when a committed run is marked failed and rejects invalid failure stages', function () {
    $manifest = $this->runs->create();
    $runId = $manifest['run_id'];
    $this->runs->recordRun($runId, [
        ['type' => 'unit', 'id' => 'unit-1'],
    ], [
        'UNIT_ROOT' => ['type' => 'unit', 'id' => 'unit-1'],
    ]);

    expect(fn () => $this->runs->markFailed($runId, false, 'Not Valid'))
        ->toThrow(RuntimeException::class, 'Invalid fixture failure stage identifier.');

    $this->runs->markFailed($runId, false, 'after_commit');
    $failed = $this->runs->get($runId);
    expect($failed['status'])->toBe('failed')
        ->and($failed['failure_stage'])->toBe('after_commit')
        ->and($failed['resources'])->toBe([['type' => 'unit', 'id' => 'unit-1']])
        ->and($failed['aliases'])->toBe(['UNIT_ROOT' => ['type' => 'unit', 'id' => 'unit-1']]);
});
