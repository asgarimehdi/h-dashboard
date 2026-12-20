<?php

namespace Tests\Feature;

use FilesystemIterator;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Issue #2048 — the report must distinguish "has a test" from "has a test
 * that asserts behaviour", and the CI ratchet must be blocking only for the
 * components a PR changes.
 *
 * #1045 built the first version of this report; #2048 replaced its reference
 * count with the owner's definition: a test is BEHAVIOURAL for a component
 * when it is attributed to that component AND asserts a database row, a
 * dispatched event, or an error/validation outcome. Partial views are no
 * longer counted as untested — they are attributed to the component that
 * includes them.
 *
 * These tests pin the contract, not a snapshot: method counts and file kinds
 * are recomputed from the repository in PHP, so adding a component or a test
 * never breaks them — a report that stops listing a file, drifts from
 * reality, loses its worst-first ordering, or claims a smoke test is
 * behavioural does.
 */
class CoverageReportComponentTableTest extends TestCase
{
    /**
     * Cached across tests in this process: the script scans every test file
     * once per run (about two seconds), and every case below reads one output.
     */
    private static ?string $report = null;

    private static ?string $json = null;

    private function report(): string
    {
        if (self::$report !== null) {
            return self::$report;
        }

        $jsonPath = storage_path('framework/testing/livewire-coverage-'.getmypid().'.json');

        exec(
            'bash '.escapeshellarg(base_path('scripts/coverage-report.sh'))
            .' --json='.escapeshellarg($jsonPath)
            .' 2>&1',
            $output,
            $exit
        );

        $this->assertSame(
            0,
            $exit,
            "coverage-report.sh must stay informational, it can never fail:\n".implode("\n", $output)
        );

        self::$report = implode("\n", $output);
        self::$json = (string) file_get_contents($jsonPath);
        @unlink($jsonPath);

        return self::$report;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodedJson(): array
    {
        $this->report();

        $decoded = json_decode(self::$json, true);

        $this->assertIsArray($decoded, 'the report did not write a valid JSON artifact');
        $this->assertSame(1, $decoded['schema'] ?? null, 'the JSON schema version drifted');

        return $decoded;
    }

    private function workflow(): string
    {
        return (string) file_get_contents(base_path('.github/workflows/test.yml'));
    }

    /**
     * The `coverage-report:` job body — from its key to the next top-level job.
     * The lookahead only matches a line indented by EXACTLY two spaces, which
     * is what a sibling job key looks like; every line inside the block is
     * indented by four or more.
     */
    private function coverageReportJob(): string
    {
        $matched = preg_match('/^  coverage-report:\n(.*?)(?=^  [a-z-]+:)/ms', $this->workflow(), $matches);

        $this->assertSame(1, $matched, 'the coverage-report job vanished from test.yml');

        $block = trim((string) ($matches[1] ?? ''));
        $this->assertNotSame('', $block, 'the coverage-report job block is empty');

        return $block;
    }

    private function livewireGuardJob(): string
    {
        $matched = preg_match('/^  livewire-test-guard:\n(.*?)(?=^  [a-z-]+:)/ms', $this->workflow(), $matches);

        $this->assertSame(1, $matched, 'the livewire-test-guard job vanished from test.yml');

        return trim((string) ($matches[1] ?? ''));
    }

    /**
     * Every Blade file under resources/views/livewire, counted independently
     * of the report: `public function` occurrences and whether the file
     * declares an anonymous component class (both Livewire 4 spellings) or is
     * a partial view.
     *
     * @return array<string, array{methods: int, kind: string}>
     */
    private function expectedRows(): array
    {
        $rows = [];

        foreach ($this->filesUnder('resources/views/livewire') as $path) {
            if (! str_ends_with($path, '.blade.php')) {
                continue;
            }

            $relative = (string) preg_replace(
                '#^.*/resources/views/livewire/#',
                '',
                str_replace('\\', '/', $path)
            );
            $relative = (string) preg_replace('/\.blade\.php$/', '', $relative);

            $slash = (string) preg_replace('/\x{26A1}[\x{FE0E}\x{FE0F}]?/u', '', $relative);
            $dot = str_replace('/', '.', $slash);

            $source = (string) file_get_contents($path);
            $hasClass = preg_match('/\bnew\s+class\s+extends\s+Component\b/', $source) === 1;

            $rows[$dot] = [
                'methods' => $hasClass ? substr_count($source, 'public function') : 0,
                'kind' => $hasClass ? 'component-class' : 'partial-view',
            ];
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function filesUnder(string $relativeDirectory): array
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(base_path($relativeDirectory), FilesystemIterator::SKIP_DOTS)
        );

        $paths = [];
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $paths[] = $file->getPathname();
            }
        }

        sort($paths);

        return $paths;
    }

    /**
     * The printed table rows, in document order (worst first).
     *
     * @return list<array{name: string, methods: int, refs: int, behavioural: int, kind: string}>
     */
    private function reportRows(): array
    {
        preg_match_all('/^(\S+) +(\d+) +(\d+) +(\d+) +(\S+)$/m', $this->report(), $matches, PREG_SET_ORDER);

        $rows = [];
        foreach ($matches as $match) {
            $rows[] = [
                'name' => (string) ($match[1] ?? ''),
                'methods' => (int) ($match[2] ?? 0),
                'refs' => (int) ($match[3] ?? 0),
                'behavioural' => (int) ($match[4] ?? 0),
                'kind' => (string) ($match[5] ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * The issue's own smoke check: the reporting job keeps reporting and
     * never gates — `continue-on-error`, the script invocation, and the
     * Clover handoff #1011 introduced.
     */
    public function test_the_coverage_report_job_stays_non_blocking_and_still_runs_the_script(): void
    {
        $job = $this->coverageReportJob();

        $this->assertStringContainsString(
            'continue-on-error: true',
            $job,
            'the coverage-report job turned blocking: it must never fail the build'
        );

        $this->assertStringContainsString(
            'bash scripts/coverage-report.sh',
            $job,
            'the job no longer runs the reporting entrypoint, so the component table never prints'
        );

        $this->assertStringNotContainsString(
            'vendor/bin/pest',
            $job,
            'the job re-runs the suite: #1011 moved the pest run to the `test` job and hands the Clover over as an artifact'
        );

        $this->assertStringContainsString(
            '--json=livewire-coverage.json',
            $job,
            'the job no longer writes the machine-readable artifact (#2048)'
        );

        $this->assertStringContainsString(
            '--markdown=livewire-coverage.md',
            $job,
            'the job no longer writes the sticky PR comment body (#2048)'
        );

        $this->assertMatchesRegularExpression(
            '/uses: actions\/download-artifact@\S+(?:\s+#\s*\S+)?\s*\n\s*with:\s*\n\s*name: coverage-xml/',
            $job,
            'the job must download the `coverage-xml` artifact the `test` job uploads: a drift here silently reports "no data" (the #865 trap)'
        );

        $this->assertMatchesRegularExpression(
            '/uses: actions\/upload-artifact@\S+(?:\s+#\s*\S+)?\s*\n\s*if: always\(\)\s*\n\s*with:\s*\n\s*name: livewire-coverage/',
            $job,
            'the JSON artifact is not uploaded (#2048 owner decision #6)'
        );

        $this->assertStringContainsString(
            '<!-- livewire-coverage-report -->',
            $job,
            'the sticky PR comment marker is missing, so every push would add a new comment'
        );

        $this->assertStringContainsString(
            'pull-requests: write',
            $job,
            'the job cannot comment on the PR without a job-scoped write permission'
        );
    }

    /**
     * Issue #2048 owner decision #2: informational for the whole tree,
     * BLOCKING for a component a PR adds or changes. The guard job must be a
     * real (non-continue-on-error) pull-request job with full history so it
     * can diff the merge base.
     */
    public function test_the_changed_component_guard_is_blocking_and_pull_request_only(): void
    {
        $job = $this->livewireGuardJob();

        $this->assertStringNotContainsString(
            'continue-on-error',
            $job,
            'the changed-component guard is informational again: the owner made it blocking'
        );

        $this->assertStringContainsString(
            'if: github.event_name == \'pull_request\'',
            $job,
            'the guard needs a base branch, so it must be a pull-request-only job'
        );

        $this->assertStringContainsString(
            'fetch-depth: 0',
            $job,
            'a depth-1 checkout cannot see the merge base the guard diffs'
        );

        $this->assertStringContainsString(
            'php scripts/livewire-test-guard.php',
            $job,
            'the guard job no longer runs the guard'
        );

        $this->assertStringContainsString(
            'github.base_ref',
            $job,
            'the guard is not given the PR base branch'
        );
    }

    /**
     * The #865 lock, which #1045 and #2048 explicitly do not reopen: the
     * blocking gate stays where it is, and Blade components stay out of the
     * denominator.
     */
    public function test_the_blocking_gate_and_the_coverage_denominator_are_untouched(): void
    {
        $this->assertStringContainsString(
            '--min=80',
            $this->workflow(),
            'the blocking gate changed: #2048 is behavioural coverage, not a coverage-threshold change'
        );

        $matched = preg_match('#<source>.*?</source>#s', (string) file_get_contents(base_path('phpunit.xml')), $sourceBlock);

        $this->assertSame(1, $matched, 'phpunit.xml has no <source> block');

        $source = strtolower((string) ($sourceBlock[0] ?? ''));

        $this->assertStringContainsString(
            'app</directory>',
            $source,
            'the app/ include that defines the gate is gone'
        );

        $this->assertStringNotContainsString(
            'livewire',
            $source,
            'Blade components joined the coverage denominator — out of scope for #2048 (#865 locks it)'
        );
    }

    /**
     * The table itself: every Blade file listed exactly once, worst first,
     * with kinds and method counts matching an independent count.
     */
    public function test_the_report_lists_every_component_worst_first_with_totals_matching_the_repository(): void
    {
        $expected = $this->expectedRows();
        $rows = $this->reportRows();

        $this->assertStringContainsString(
            'Livewire behavioral coverage',
            $this->report(),
            'the component section of the report is missing'
        );

        $this->assertCount(
            count($expected),
            $rows,
            'the table must list every Blade file under resources/views/livewire'
        );

        $this->assertSame(
            count($expected),
            count(array_unique(array_column($rows, 'name'))),
            'a component is listed more than once'
        );

        // Ordering — the point of "worst first": fewest behavioural tests
        // ascending, then most public methods descending, then name.
        for ($i = 1; $i < count($rows); $i++) {
            $previous = $rows[$i - 1];
            $current = $rows[$i];

            $this->assertGreaterThanOrEqual(
                $previous['behavioural'],
                $current['behavioural'],
                "the table is not sorted worst first at \"{$current['name']}\""
            );

            if ($current['behavioural'] === $previous['behavioural']) {
                $this->assertLessThanOrEqual(
                    $previous['methods'],
                    $current['methods'],
                    "components with equal behavioural counts must break the tie by methods at \"{$current['name']}\""
                );
            }
        }

        foreach ($rows as $row) {
            $this->assertArrayHasKey(
                $row['name'],
                $expected,
                "\"{$row['name']}\" is printed but is not a file under resources/views/livewire"
            );

            $this->assertSame(
                $expected[$row['name']]['kind'],
                $row['kind'],
                "the kind for \"{$row['name']}\" drifted from the repository"
            );

            $this->assertSame(
                $expected[$row['name']]['methods'],
                $row['methods'],
                "the public-method count for \"{$row['name']}\" drifted from the repository"
            );

            $this->assertLessThanOrEqual(
                $row['refs'],
                $row['behavioural'],
                "behavioural tests cannot exceed attributed references for \"{$row['name']}\""
            );
        }

        $classes = array_values(array_filter($expected, static fn (array $row): bool => $row['kind'] === 'component-class'));
        $partials = array_values(array_filter($expected, static fn (array $row): bool => $row['kind'] === 'partial-view'));

        $this->assertStringContainsString(
            sprintf(
                'Totals: %d component classes, %d partial views, %d public methods,',
                count($classes),
                count($partials),
                array_sum(array_column($classes, 'methods')),
            ),
            $this->report(),
            'the totals line disagrees with an independent count of the repository'
        );
    }

    /**
     * Partial views are not components: they must be excluded from the
     * "no behavioural test" denominator and attributed to the component that
     * includes them (#2048 owner decision #4).
     */
    public function test_partial_views_are_attributed_and_excluded_from_the_untested_denominator(): void
    {
        $json = $this->decodedJson();
        $partials = array_values(array_filter(
            $json['components'],
            static fn (array $component): bool => $component['kind'] === 'partial-view',
        ));

        $this->assertNotEmpty($partials, 'the repository has partial views; the report found none');

        $this->assertStringContainsString(
            'Partial views (attributed to parents, excluded from the untested denominator):',
            $this->report(),
            'the partial-view section is missing'
        );

        foreach ($partials as $partial) {
            $this->assertNotSame(
                [],
                $partial['parents'],
                "partial view \"{$partial['name']}\" has no resolved parent"
            );
        }

        // The named components that used to dominate the old zero-reference
        // list are partials, not untested components.
        $names = array_column($partials, 'name');
        foreach (['hardware.table', 'hardware._form-create', 'partials.unit-tree-picker', 'tickets._comment-node'] as $named) {
            $this->assertContains($named, $names, "the named partial is missing: {$named}");
        }

        $untestedLine = preg_match('/Components with no behavioural test: (\d+) of (\d+)/', $this->report(), $match);
        $this->assertSame(1, $untestedLine, 'the no-behavioural-test counter is missing');

        $this->assertSame(
            (string) count(array_filter(
                $json['components'],
                static fn (array $component): bool => $component['kind'] === 'component-class' && $component['behavioral_tests'] === 0,
            )),
            $match[1],
            'the no-behavioural-test counter disagrees with the JSON'
        );

        $this->assertSame(
            (string) count(array_filter(
                $json['components'],
                static fn (array $component): bool => $component['kind'] === 'component-class',
            )),
            $match[2],
            'the no-behavioural-test denominator is not the number of component classes'
        );
    }

    /**
     * The list under the counter is exactly the component classes with zero
     * behavioural tests — no partial, no component that has one.
     */
    public function test_the_no_behavioural_test_list_is_exactly_the_zero_components(): void
    {
        $json = $this->decodedJson();

        $expected = array_values(array_map(
            static fn (array $component): string => $component['name'],
            array_filter(
                $json['components'],
                static fn (array $component): bool => $component['kind'] === 'component-class' && $component['behavioral_tests'] === 0,
            ),
        ));
        sort($expected);

        preg_match_all('/^  - (\S+) \(\d+ public methods; \d+ attributed references, 0 behavioural\)$/m', $this->report(), $listed);
        $listedNames = $listed[1] ?? [];
        sort($listedNames);

        $this->assertSame($expected, $listedNames, 'the no-behavioural-test list drifted from the JSON');

        // #2411 added the last missing behavioural tests, so this repository
        // now has zero smoke-only components. Prove the warning list still
        // surfaces one with a synthetic fixture, so an empty list cannot hide
        // a broken smoke-only report path.
        $fixture = storage_path('framework/testing/livewire-smoke-fixture-'.getmypid());
        File::deleteDirectory($fixture);
        File::ensureDirectoryExists($fixture.'/resources/views/livewire/demo');
        File::put(
            $fixture.'/resources/views/livewire/demo/smoke.blade.php',
            "<?php\n\nuse Livewire\\Component;\n\nreturn new class extends Component {\n    public function mount(): void {}\n};\n?>\n<div>smoke</div>\n"
        );
        File::ensureDirectoryExists($fixture.'/tests/Feature');
        File::put(
            $fixture.'/tests/Feature/SmokeDemoTest.php',
            "<?php\n\nnamespace Tests\\Feature;\n\nuse Livewire\\Livewire;\nuse Tests\\TestCase;\n\nclass SmokeDemoTest extends TestCase\n{\n    public function test_smoke_only(): void\n    {\n        Livewire::test('demo.smoke')->assertStatus(200);\n    }\n}\n"
        );

        try {
            require_once base_path('scripts/livewire-coverage.php');

            $text = lc_render_text(lc_analyze($fixture));

            $this->assertStringContainsString(
                'Components with no behavioural test: 1 of 1',
                $text,
                'the smoke-only counter disappeared from the report'
            );
            $this->assertStringContainsString(
                '  - demo.smoke (1 public methods; 1 attributed references, 0 behavioural)',
                $text,
                'a smoke-only component is no longer listed under the warning'
            );
        } finally {
            File::deleteDirectory($fixture);
        }
    }

    /**
     * The machine-readable artifact is the source of truth for the future
     * ratchet: schema, totals and the component list must agree with the
     * printed table.
     */
    public function test_the_json_artifact_matches_the_printed_table(): void
    {
        $json = $this->decodedJson();
        $rows = $this->reportRows();
        $byName = array_column($json['components'], null, 'name');

        $this->assertCount(count($rows), $json['components'], 'the JSON and the table list a different number of files');

        foreach ($rows as $row) {
            $this->assertArrayHasKey($row['name'], $byName, "the JSON is missing \"{$row['name']}\"");
            $this->assertSame($row['methods'], $byName[$row['name']]['public_methods']);
            $this->assertSame($row['refs'], $byName[$row['name']]['references']);
            $this->assertSame($row['behavioural'], $byName[$row['name']]['behavioral_tests']);
            $this->assertSame($row['kind'], $byName[$row['name']]['kind']);
        }

        $this->assertSame(count($rows), $json['totals']['files']);
        $this->assertSame(
            array_sum(array_column($rows, 'behavioural')),
            $json['totals']['behavioral_tests'],
            'the behavioural total does not sum the component rows'
        );
    }
}
