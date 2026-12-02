#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Issue #2048 — the one blocking half of the Livewire coverage policy.
 *
 * The report is informational for the whole tree (owner decision #2): the
 * baseline has components with no behavioural test and #2048 does not freeze
 * them into a red build. The RATCHET is per pull request: every component
 * class this PR adds or changes must have at least one behavioural test — a
 * test attributed to it that asserts a database row, a dispatched event, or
 * an error/validation outcome (the same definition the report uses).
 *
 * "Changed" is `git diff base...head -- resources/views/livewire`, so a
 * component that was only moved by a rename is still checked at its new path.
 * Partial views have no class of their own; they are covered through their
 * parent and are skipped.
 *
 * Usage:
 *   php scripts/livewire-test-guard.php [--base=origin/beta] [--head=HEAD]
 *   php scripts/livewire-test-guard.php --files=path/to/one.blade.php,path/to/two.blade.php
 *
 * Exit: 0 = every changed component has a behavioural test (or none changed),
 *       1 = at least one changed component does not,
 *       2 = the guard itself could not run (git error, bad root).
 */

require_once __DIR__.'/livewire-coverage.php';

/**
 * @param  list<string>  $argv
 * @return array{root: string, base: string, head: string, files: ?string}
 */
function lc_guard_options(array $argv): array
{
    $options = [
        'root' => dirname(__DIR__),
        'base' => 'origin/beta',
        'head' => 'HEAD',
        'files' => null,
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if (preg_match('/^--(root|base|head|files)=(.*)$/', $argument, $match) === 1) {
            $options[$match[1]] = $match[2];
        }
    }

    return $options;
}

/**
 * @return list<string>
 */
function lc_guard_changed_files(string $root, string $base, string $head): array
{
    $command = sprintf(
        'git -C %s diff --name-only --diff-filter=AMR %s...%s -- resources/views/livewire',
        escapeshellarg($root),
        escapeshellarg($base),
        escapeshellarg($head),
    );

    exec($command.' 2>&1', $output, $status);

    if ($status !== 0) {
        fwrite(STDERR, "livewire-test-guard: git diff failed (exit {$status}):\n".implode("\n", $output)."\n");

        exit(2);
    }

    return array_values(array_filter(array_map('trim', $output)));
}

/**
 * @param  list<string>  $changedFiles
 * @param  array<string, mixed>  $report
 * @return list<array{name: string, file: string, behavioral_tests: int, kind: string}>
 */
function lc_guard_evaluate(array $changedFiles, array $report): array
{
    $byFile = [];

    foreach ($report['components'] as $component) {
        $byFile[$component['file']] = $component;
    }

    $evaluated = [];

    foreach ($changedFiles as $file) {
        $file = ltrim(str_replace('\\', '/', $file), './');

        if (! str_ends_with($file, '.blade.php') || ! isset($byFile[$file])) {
            continue;
        }

        $component = $byFile[$file];

        if ($component['kind'] !== 'component-class') {
            continue;
        }

        $evaluated[] = [
            'name' => $component['name'],
            'file' => $file,
            'behavioral_tests' => $component['behavioral_tests'],
            'kind' => $component['kind'],
        ];
    }

    return $evaluated;
}

/**
 * @param  list<string>  $argv
 */
function lc_guard_main(array $argv): int
{
    $options = lc_guard_options($argv);
    $root = rtrim($options['root'], '/');

    if (! is_dir($root.'/resources/views/livewire')) {
        fwrite(STDERR, "livewire-test-guard: {$root} does not look like the h-dashboard root.\n");

        return 2;
    }

    if ($options['files'] !== null) {
        $changed = array_values(array_filter(array_map('trim', explode(',', $options['files']))));
        $source = '--files';
    } else {
        $changed = lc_guard_changed_files($root, $options['base'], $options['head']);
        $source = $options['base'].'...'.$options['head'];
    }

    $report = lc_analyze($root);
    $evaluated = lc_guard_evaluate($changed, $report);

    echo "=== Livewire behavioural test guard (issue #2048) ===\n";
    echo "Scope: {$source}\n";
    echo 'Changed component classes: '.count($evaluated)."\n\n";

    if ($evaluated === []) {
        echo "No component class changed; nothing to check.\n";

        return 0;
    }

    $failures = [];

    foreach ($evaluated as $component) {
        $status = $component['behavioral_tests'] > 0 ? 'OK  ' : 'FAIL';
        echo sprintf(
            "%s %-44s %3d behavioural test%s\n",
            $status,
            $component['name'],
            $component['behavioral_tests'],
            $component['behavioral_tests'] === 1 ? '' : 's',
        );

        if ($component['behavioral_tests'] === 0) {
            $failures[] = $component;
        }
    }

    echo "\n";

    if ($failures === []) {
        echo "Every changed component class has at least one behavioural test.\n";

        return 0;
    }

    echo 'FAILED: '.count($failures)." changed component class(es) have no behavioural test.\n";
    echo "Add at least one test that names the component and asserts a database row,\n";
    echo "a dispatched event, or an error/validation outcome (assertOk alone is smoke).\n";

    foreach ($failures as $failure) {
        echo '  - '.$failure['name'].' ('.$failure['file'].")\n";
    }

    return 1;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    exit(lc_guard_main($argv));
}
