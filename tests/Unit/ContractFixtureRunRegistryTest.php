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
