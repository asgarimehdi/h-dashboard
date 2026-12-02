#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Issue #2048 — behavioural coverage for the single-file Livewire components
 * whose logic lives in `resources/views/livewire/**\/*.blade.php`.
 *
 * `phpunit.xml` only puts `app/` in the coverage denominator, so a Blade
 * component can lose every one of its behaviours without moving the
 * `--min=80` gate. Issue #1045 added a report that counted *references*; this
 * script replaces that count with the definition the owner chose in #2048:
 *
 *   A test is BEHAVIOURAL for a component when it is attributed to that
 *   component AND it asserts an OUTCOME — a database row, a dispatched event,
 *   or an error/validation result. `assertOk()` / `assertStatus(200)` alone is
 *   smoke, not behaviour.
 *
 * Attribution is the machine-readable naming contract: the test must name the
 * component (`Livewire::test('tickets.inbox')`, either separator, `⚡` stripped)
 * or consume a dataset that names it. Tests that mount a component through a
 * file-local helper are followed one call-graph deep.
 *
 * Two parser bugs from the #1045 script are fixed here:
 *   - Livewire 4's official SFC syntax is `new class extends Component`, with
 *     no `return`. Three components (including `tickets.inbox`) were counted
 *     as zero lines and reported as if they had no logic.
 *   - `TEST-REFS` counted textual `test('<name>'` occurrences, so it
 *     over-counted repeated mounts and missed dataset rows. It now counts
 *     distinct attributed test blocks.
 *
 * Partial views are separated from component classes and attributed to the
 * component(s) that include them, so "N files with no test" can never count a
 * partial as untested.
 *
 * Usage:
 *   php scripts/livewire-coverage.php [--json=path] [--markdown=path] [--clover=path] [--root=path]
 *
 * Exit: 0 on a successful report (always — this is informational).
 */
const LC_SCHEMA_VERSION = 1;

/**
 * Outcome assertions that prove a test checked an effect rather than "did not
 * throw". Owner decision in #2048: database, event, or error.
 *
 * @var list<string>
 */
const LC_EFFECT_ASSERTIONS = [
    'assertDatabaseHas',
    'assertDatabaseMissing',
    'assertDatabaseCount',
    'assertDatabaseEmpty',
    'assertSoftDeleted',
    'assertNotSoftDeleted',
    'assertModelExists',
    'assertModelMissing',
    'assertDispatched',
    'assertNotDispatched',
    'assertNothingDispatched',
    'assertEventDispatched',
    'assertEventNotDispatched',
    'assertForbidden',
    'assertUnauthorized',
    'assertNotFound',
    'assertHasErrors',
    'assertInvalid',
    'assertSessionHasErrors',
    'assertJsonValidationErrors',
    'expectException',
    'assertThrows',
];

/**
 * @param  array{0: int, 1: string, 2: int}|string  $token
 */
function lc_is_insignificant(array|string $token): bool
{
    if (is_string($token)) {
        return false;
    }

    return in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG], true);
}

/**
 * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
 * @return list<int>
 */
function lc_significant_indices(array $tokens): array
{
    $indices = [];

    foreach ($tokens as $index => $token) {
        if (! lc_is_insignificant($token)) {
            $indices[] = $index;
        }
    }

    return $indices;
}

/**
 * Match an opening `(`, `{` or `[` to its closing sibling. String, comment and
 * heredoc bodies are skipped so braces inside them cannot move the depth.
 *
 * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
 */
function lc_match_delimiter(array $tokens, int $openIndex): ?int
{
    $open = $tokens[$openIndex] ?? null;

    if (! is_string($open)) {
        return null;
    }

    $pairs = ['(' => ')', '{' => '}', '[' => ']'];

    if (! isset($pairs[$open])) {
        return null;
    }

    $close = $pairs[$open];
    $depth = 0;
    $inDoubleQuote = false;
    $inBacktick = false;
    $inHeredoc = false;
    $count = count($tokens);

    for ($i = $openIndex; $i < $count; $i++) {
        $token = $tokens[$i];

        if (is_array($token)) {
            if ($token[0] === T_START_HEREDOC) {
                $inHeredoc = true;
            } elseif ($token[0] === T_END_HEREDOC) {
                $inHeredoc = false;
            }

            continue;
        }

        if ($inHeredoc) {
            continue;
        }

        if ($token === '"') {
            $inDoubleQuote = ! $inDoubleQuote;

            continue;
        }

        if ($token === '`') {
            $inBacktick = ! $inBacktick;

            continue;
        }

        if ($inDoubleQuote || $inBacktick) {
            continue;
        }

        if ($token === $open) {
            $depth++;
        } elseif ($token === $close) {
            $depth--;

            if ($depth === 0) {
                return $i;
            }
        }
    }

    return null;
}

/**
 * The anonymous component class body, if this Blade file declares one.
 * Livewire 4 accepts both `return new class extends Component` and the official
 * `new class extends Component` form; both are recognised.
 *
 * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
 * @return array{open: int, close: int}|null
 */
function lc_class_range(array $tokens): ?array
{
    $significant = lc_significant_indices($tokens);
    $count = count($significant);

    for ($position = 0; $position < $count; $position++) {
        $index = $significant[$position];
        $token = $tokens[$index];

        if (! is_array($token) || $token[0] !== T_CLASS) {
            continue;
        }

        // Anonymous class: the previous significant token is `new`.
        $previous = $position > 0 ? $tokens[$significant[$position - 1]] : null;

        if (! is_array($previous) || $previous[0] !== T_NEW) {
            continue;
        }

        // Walk to the class body's opening brace.
        for ($cursor = $position + 1; $cursor < $count; $cursor++) {
            $candidate = $tokens[$significant[$cursor]];

            if (is_string($candidate) && $candidate === '{') {
                $close = lc_match_delimiter($tokens, $significant[$cursor]);

                return $close === null ? null : ['open' => $significant[$cursor], 'close' => $close];
            }
        }
    }

    return null;
}

/**
 * Static facts about one Blade file: is it a component class or a partial,
 * how many public methods, and how many significant source lines its class
 * body holds.
 *
 * @return array{kind: string, public_methods: int, executable_lines: int}
 */
function lc_component_info(string $source): array
{
    $tokens = token_get_all($source);
    $range = lc_class_range($tokens);

    if ($range === null) {
        return ['kind' => 'partial-view', 'public_methods' => 0, 'executable_lines' => 0];
    }

    $methods = 0;
    $lines = [];
    $significant = lc_significant_indices($tokens);
    $lineMap = lc_token_line_map($tokens);

    foreach ($significant as $position => $index) {
        $token = $tokens[$index];

        if ($index <= $range['open'] || $index >= $range['close']) {
            continue;
        }

        $lines[$lineMap[$index]] = true;

        if (! is_array($token) || $token[0] !== T_PUBLIC) {
            continue;
        }

        // `public function` may carry `static`, `abstract`, `final` or
        // `readonly` between the visibility and the keyword.
        for ($cursor = $position + 1; $cursor < count($significant); $cursor++) {
            $candidate = $tokens[$significant[$cursor]];

            if (is_array($candidate) && in_array($candidate[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            if (is_array($candidate) && in_array($candidate[0], [T_STATIC, T_ABSTRACT, T_FINAL, T_READONLY], true)) {
                continue;
            }

            if (is_array($candidate) && $candidate[0] === T_FUNCTION) {
                $methods++;
            }

            break;
        }
    }

    unset($lines[0]);

    return ['kind' => 'component-class', 'public_methods' => $methods, 'executable_lines' => count($lines)];
}

/**
 * Extract the quoted string names used by `dataset('name', [...])` definitions
 * in one test file.
 *
 * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
 * @return array<string, string>
 */
function lc_dataset_bodies(array $tokens): array
{
    $datasets = [];
    $significant = lc_significant_indices($tokens);
    $count = count($significant);

    for ($position = 0; $position < $count; $position++) {
        $index = $significant[$position];
        $token = $tokens[$index];

        if (! is_array($token) || $token[0] !== T_STRING || $token[1] !== 'dataset') {
            continue;
        }

        $previous = $position > 0 ? $tokens[$significant[$position - 1]] : null;

        if (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
            continue;
        }

        if (! isset($significant[$position + 1]) || $tokens[$significant[$position + 1]] !== '(') {
            continue;
        }

        $open = $significant[$position + 1];
        $close = lc_match_delimiter($tokens, $open);

        if ($close === null) {
            continue;
        }

        $text = lc_block_text($tokens, $open, $close);

        if (preg_match("/^\(\s*'([^']+)'\s*,/", $text, $match) === 1) {
            $datasets[$match[1]] = $text;
        } elseif (preg_match('/^\(\s*"([^"]+)"\s*,/', $text, $match) === 1) {
            $datasets[$match[1]] = $text;
        }
    }

    return $datasets;
}

/**
 * Token index => source line. `token_get_all` records a line only for array
 * tokens; punctuation tokens (a lone `}`, `;`, `)`) carry none, and dropping
 * them would under-count the very lines the executable-line metric is meant
 * to see.
 *
 * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
 * @return array<int, int>
 */
function lc_token_line_map(array $tokens): array
{
    $map = [];
    $line = 1;

    foreach ($tokens as $index => $token) {
        $map[$index] = $line;
        $text = is_array($token) ? $token[1] : $token;
        $line += substr_count($text, "\n");
    }

    return $map;
}

/**
 * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
 */
function lc_token_text(array $tokens, int $from, int $to): string
{
    $text = '';

    for ($i = $from; $i <= $to; $i++) {
        $text .= is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
    }

    return $text;
}

/**
 * Test-block text with heredoc/nowdoc bodies removed.
 *
 * A fixture string inside a test can itself contain `Livewire::test('x')` and
 * `assertForbidden()`. That is data, not an executed mount, so counting it
 * would attribute the analyzer's own fixtures to real components and inflate
 * both REFS and BEHAV. The heredoc delimiters are dropped with the body; the
 * surrounding code is untouched.
 *
 * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
 */
function lc_block_text(array $tokens, int $from, int $to): string
{
    $text = '';
    $inHeredoc = false;

    for ($i = $from; $i <= $to; $i++) {
        $token = $tokens[$i];

        if (is_array($token)) {
            if ($token[0] === T_START_HEREDOC) {
                $inHeredoc = true;

                continue;
            }

            if ($token[0] === T_END_HEREDOC) {
                $inHeredoc = false;

                continue;
            }

            if (! $inHeredoc) {
                $text .= $token[1];
            }

            continue;
        }

        if (! $inHeredoc) {
            $text .= $token;
        }
    }

    return $text;
}

/**
 * Named function bodies in a test file, used to follow a test's helper calls
 * one call-graph deep.
 *
 * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
 * @return array<string, string>
 */
function lc_function_bodies(array $tokens): array
{
    $bodies = [];
    $significant = lc_significant_indices($tokens);
    $count = count($significant);

    for ($position = 0; $position < $count; $position++) {
        $index = $significant[$position];
        $token = $tokens[$index];

        if (! is_array($token) || $token[0] !== T_FUNCTION) {
            continue;
        }

        $nameIndex = $significant[$position + 1] ?? null;

        if ($nameIndex === null || ! is_array($tokens[$nameIndex]) || $tokens[$nameIndex][0] !== T_STRING) {
            continue;
        }

        $name = $tokens[$nameIndex][1];

        // Find the body brace after the parameter list.
        for ($cursor = $position + 2; $cursor < $count; $cursor++) {
            $candidate = $tokens[$significant[$cursor]];

            if (is_string($candidate) && $candidate === '{') {
                $close = lc_match_delimiter($tokens, $significant[$cursor]);

                if ($close !== null) {
                    $bodies[$name] = lc_block_text($tokens, $significant[$cursor], $close);
                }

                break;
            }

            // A semicolon means an abstract/interface declaration: no body.
            if (is_string($candidate) && $candidate === ';') {
                break;
            }
        }
    }

    return $bodies;
}

/**
 * Every test block in one file. A block is either a PHPUnit method (`test_*`
 * or `#[Test]`) or a Pest `test('…', fn)` / `it('…', fn)` statement.
 *
 * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
 * @return list<array{name: string, text: string}>
 */
function lc_test_blocks(array $tokens): array
{
    $blocks = [];
    $significant = lc_significant_indices($tokens);
    $count = count($significant);
    $pendingTestAttribute = false;
    $seenStarts = [];

    for ($position = 0; $position < $count; $position++) {
        $index = $significant[$position];
        $token = $tokens[$index];

        if (! is_array($token)) {
            continue;
        }

        if ($token[0] === T_ATTRIBUTE) {
            $close = lc_match_delimiter($tokens, $index);
            $text = $close === null ? '' : lc_token_text($tokens, $index, $close);
            $pendingTestAttribute = preg_match('/(?:^|\\\\|\[)Test\b/', $text) === 1;

            continue;
        }

        if ($token[0] === T_FUNCTION) {
            $nameIndex = $significant[$position + 1] ?? null;
            $name = null;

            if ($nameIndex !== null && is_array($tokens[$nameIndex]) && $tokens[$nameIndex][0] === T_STRING) {
                $name = $tokens[$nameIndex][1];
            }

            $isTest = $name !== null && (str_starts_with($name, 'test') || $pendingTestAttribute);

            if ($isTest) {
                for ($cursor = $position + 2; $cursor < $count; $cursor++) {
                    $candidate = $tokens[$significant[$cursor]];

                    if (is_string($candidate) && $candidate === '{') {
                        $close = lc_match_delimiter($tokens, $significant[$cursor]);

                        if ($close !== null && ! isset($seenStarts[$index])) {
                            $blocks[] = [
                                'name' => (string) $name,
                                'text' => lc_block_text($tokens, $index, $close),
                            ];
                            $seenStarts[$index] = true;
                        }

                        break;
                    }

                    if (is_string($candidate) && $candidate === ';') {
                        break;
                    }
                }
            }

            $pendingTestAttribute = false;

            continue;
        }

        if ($token[0] !== T_STRING || ! in_array(strtolower($token[1]), ['test', 'it'], true)) {
            continue;
        }

        // Only Pest declarations: `test('name', …)` / `it('name', …)`.
        $previous = $position > 0 ? $tokens[$significant[$position - 1]] : null;

        if (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION, T_NEW], true)) {
            continue;
        }

        if (isset($seenStarts[$index])) {
            continue;
        }

        $openIndex = $significant[$position + 1] ?? null;

        if ($openIndex === null || $tokens[$openIndex] !== '(') {
            continue;
        }

        $firstArgumentIndex = $significant[$position + 2] ?? null;

        if ($firstArgumentIndex === null || ! is_array($tokens[$firstArgumentIndex]) || $tokens[$firstArgumentIndex][0] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }

        $close = lc_match_delimiter($tokens, $openIndex);

        if ($close === null) {
            continue;
        }

        // Extend through chained calls (`->with(…)`, `->group(…)`) to the
        // statement's semicolon so dataset attribution sees the chain.
        $end = $close;
        $depth = 0;
        $closePosition = array_search($close, $significant, true);

        if ($closePosition === false) {
            continue;
        }

        for ($cursor = $closePosition + 1; $cursor < $count; $cursor++) {
            $candidate = $tokens[$significant[$cursor]];

            if (is_string($candidate) && in_array($candidate, ['(', '{', '['], true)) {
                $depth++;
            } elseif (is_string($candidate) && in_array($candidate, [')', '}', ']'], true)) {
                $depth--;
            } elseif (is_string($candidate) && $candidate === ';' && $depth <= 0) {
                $end = $significant[$cursor];

                break;
            }
        }

        $name = trim(lc_token_text($tokens, $firstArgumentIndex, $firstArgumentIndex), '\'"');
        $blocks[] = [
            'name' => $name,
            'text' => lc_block_text($tokens, $index, $end),
        ];
        $seenStarts[$index] = true;
    }

    return $blocks;
}

/**
 * Canonical component name: strip the ⚡ SFC marker and its variation
 * selectors, normalise the separator to a dot.
 */
function lc_canonical_component(string $name): string
{
    $name = preg_replace('/\x{26A1}[\x{FE0E}\x{FE0F}]?/u', '', $name) ?? $name;

    return str_replace('/', '.', trim($name, '.'));
}

/**
 * Quoted strings in a source fragment that name a known component.
 *
 * @param  array<string, true>  $known
 * @return array<string, true>
 */
function lc_quoted_components(string $text, array $known): array
{
    $found = [];

    if (preg_match_all('/[\'"]([^\'"]+)[\'"]/', $text, $matches) === false) {
        return $found;
    }

    foreach ($matches[1] as $candidate) {
        $canonical = lc_canonical_component($candidate);

        if (isset($known[$canonical])) {
            $found[$canonical] = true;
        }
    }

    return $found;
}

/**
 * Components a test block exercises.
 *
 * Attribution order: a literal `Livewire::test('name')`; a named dataset the
 * test consumes; a file-local helper it calls; and — only when the component
 * is passed as a variable and none of the above resolved — every component
 * named in the same file (the generated-test pattern in PagesRenderTest).
 *
 * @param  array<string, true>  $known
 * @param  array<string, string>  $functionBodies
 * @param  array<string, string>  $datasetBodies
 * @param  array<string, true>  $fileComponents
 * @param  array<string, true>  $visited
 * @return array<string, true>
 */
function lc_attributed_components(
    string $blockText,
    array $known,
    array $functionBodies,
    array $datasetBodies,
    array $fileComponents,
    int $depth = 0,
    array $visited = [],
): array {
    $found = [];

    if (preg_match_all("/(?:->|::)test\\(\\s*['\"]([^'\"]+)['\"]/", $blockText, $matches) !== false) {
        foreach ($matches[1] as $candidate) {
            $canonical = lc_canonical_component($candidate);

            if (isset($known[$canonical])) {
                $found[$canonical] = true;
            }
        }
    }

    if (preg_match_all("/->with\\(\\s*['\"]([^'\"]+)['\"]\\s*\\)/", $blockText, $matches) !== false) {
        foreach ($matches[1] as $datasetName) {
            if (isset($datasetBodies[$datasetName])) {
                $found += lc_quoted_components($datasetBodies[$datasetName], $known);
            }
        }
    }

    // Inline dataset arrays: `->with(['a', 'b'])`.
    if (preg_match_all('/->with\(\s*(\[.*?\])\s*\)/s', $blockText, $matches) !== false) {
        foreach ($matches[1] as $arrayText) {
            $found += lc_quoted_components($arrayText, $known);
        }
    }

    if ($depth < 3) {
        $keywords = [
            'function', 'if', 'elseif', 'else', 'foreach', 'for', 'while', 'switch', 'match',
            'array', 'isset', 'empty', 'count', 'fn', 'use', 'return', 'static', 'new', 'list',
        ];

        if (preg_match_all('/\b([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $blockText, $matches) !== false) {
            foreach (array_unique($matches[1]) as $functionName) {
                if (in_array(strtolower($functionName), $keywords, true) || isset($visited[$functionName])) {
                    continue;
                }

                if (! isset($functionBodies[$functionName])) {
                    continue;
                }

                $visited[$functionName] = true;
                $found += lc_attributed_components(
                    $functionBodies[$functionName],
                    $known,
                    $functionBodies,
                    $datasetBodies,
                    $fileComponents,
                    $depth + 1,
                    $visited,
                );
            }
        }
    }

    if ($found === [] && preg_match('/(?:->|::)test\(\s*\$/', $blockText) === 1) {
        $found = $fileComponents;
    }

    return $found;
}

/**
 * Did this test block assert an outcome (database row, event, error)?
 */
function lc_block_has_effect(string $blockText): bool
{
    foreach (LC_EFFECT_ASSERTIONS as $assertion) {
        if (preg_match('/(?:->|::)\s*'.preg_quote($assertion, '/').'\s*\(/', $blockText) === 1) {
            return true;
        }
    }

    // A 4xx/5xx status is an error outcome; `assertStatus(200)` is smoke.
    if (preg_match('/(?:->|::)\s*assertStatus\(\s*([45]\d\d)\b/', $blockText) === 1) {
        return true;
    }

    return false;
}

/**
 * @param  array<int, array{name: string}>  $components
 * @return array<string, true>
 */
function lc_known_components(array $components): array
{
    $known = [];

    foreach ($components as $component) {
        $known[$component['name']] = true;
    }

    return $known;
}

/**
 * Build the parent map for partial views: a partial belongs to the component
 * class(es) that include it, resolved transitively through other partials.
 *
 * @param  array<string, string>  $sources  relative path => source
 * @param  array<string, string>  $kinds  canonical name => kind
 * @return array<string, list<string>>
 */
function lc_partial_parents(array $sources, array $kinds): array
{
    $direct = [];

    foreach ($sources as $path => $source) {
        $name = lc_component_name_from_path($path);

        if (($kinds[$name] ?? '') !== 'partial-view') {
            continue;
        }

        foreach ($sources as $parentPath => $parentSource) {
            if ($parentPath === $path) {
                continue;
            }

            $parentName = lc_component_name_from_path($parentPath);

            if (str_contains($parentSource, 'livewire.'.$name)
                || str_contains($parentSource, 'livewire/'.$name)
                || str_contains($parentSource, '<livewire:'.$name)
            ) {
                $direct[$name][] = $parentName;
            }
        }
    }

    $resolved = [];

    $resolve = static function (string $name, array $seen = []) use (&$resolve, $direct, $kinds): array {
        if (isset($seen[$name])) {
            return [];
        }

        $seen[$name] = true;
        $parents = [];

        foreach ($direct[$name] ?? [] as $parent) {
            if (($kinds[$parent] ?? '') === 'component-class') {
                $parents[] = $parent;
            } else {
                $parents = array_merge($parents, $resolve($parent, $seen));
            }
        }

        $parents = array_values(array_unique($parents));
        sort($parents);

        return $parents;
    };

    foreach (array_keys($direct) as $name) {
        $resolved[$name] = $resolve($name);
    }

    return $resolved;
}

function lc_component_name_from_path(string $path): string
{
    $relative = (string) preg_replace('#^resources/views/livewire/#', '', str_replace('\\', '/', $path));
    $relative = (string) preg_replace('/\.blade\.php$/', '', $relative);

    return lc_canonical_component($relative);
}

/**
 * @return list<string>
 */
function lc_files_under(string $directory, string $suffix = '.php'): array
{
    if (! is_dir($directory)) {
        return [];
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
    );

    $paths = [];

    foreach ($iterator as $file) {
        if ($file->isFile() && str_ends_with($file->getPathname(), $suffix)) {
            $paths[] = $file->getPathname();
        }
    }

    sort($paths);

    return $paths;
}

/**
 * @return array{covered: int, statements: int, percent: float}|null
 */
function lc_app_coverage(?string $clover): ?array
{
    if ($clover === null || ! is_file($clover)) {
        return null;
    }

    $xml = (string) file_get_contents($clover);

    if (preg_match('/<metrics\s+files="[0-9]+"\s+statements="([0-9]+)"[^>]*coveredstatements="([0-9]+)"/', $xml, $match) !== 1) {
        return null;
    }

    $statements = (int) $match[1];
    $covered = (int) $match[2];

    return [
        'covered' => $covered,
        'statements' => $statements,
        'percent' => $statements > 0 ? round(100 * $covered / $statements, 2) : 0.0,
    ];
}

/**
 * The whole analysis, independent of the CLI so tests can call it.
 *
 * @return array<string, mixed>
 */
function lc_analyze(string $root, ?string $clover = null): array
{
    $root = rtrim($root, '/');
    $sources = [];
    $infos = [];
    $kinds = [];

    foreach (lc_files_under($root.'/resources/views/livewire', '.blade.php') as $path) {
        $relative = lc_relative_path($path, $root);
        $source = (string) file_get_contents($path);
        $name = lc_component_name_from_path($relative);
        $sources[$relative] = $source;
        $infos[$name] = lc_component_info($source) + ['file' => $relative, 'name' => $name];
        $kinds[$name] = $infos[$name]['kind'];
    }

    // Only component classes can be mounted by `Livewire::test()`; a partial
    // view is covered through its parent. Counting a partial as its own
    // component would let a test that merely names the partial file look like
    // behavioural coverage.
    $known = lc_known_components(array_values(array_filter(
        $infos,
        static fn (array $info): bool => $info['kind'] === 'component-class',
    )));
    $references = array_fill_keys(array_keys($known), 0);
    $behavioural = array_fill_keys(array_keys($known), 0);

    foreach (lc_files_under($root.'/tests', '.php') as $path) {
        $source = (string) file_get_contents($path);
        $tokens = token_get_all($source);
        $functionBodies = lc_function_bodies($tokens);
        $datasetBodies = lc_dataset_bodies($tokens);
        $fileComponents = lc_quoted_components($source, $known);

        foreach (lc_test_blocks($tokens) as $block) {
            $attributed = lc_attributed_components(
                $block['text'],
                $known,
                $functionBodies,
                $datasetBodies,
                $fileComponents,
            );

            if ($attributed === []) {
                continue;
            }

            $hasEffect = lc_block_has_effect($block['text']);

            foreach (array_keys($attributed) as $component) {
                $references[$component]++;
                if ($hasEffect) {
                    $behavioural[$component]++;
                }
            }
        }
    }

    $parents = lc_partial_parents($sources, $kinds);
    $components = [];

    foreach ($infos as $name => $info) {
        $isComponent = $info['kind'] === 'component-class';
        $components[] = [
            'name' => $name,
            'file' => $info['file'],
            'kind' => $info['kind'],
            'parents' => $isComponent ? [] : ($parents[$name] ?? []),
            'public_methods' => $info['public_methods'],
            'executable_lines' => $info['executable_lines'],
            'references' => $references[$name] ?? 0,
            'behavioral_tests' => $behavioural[$name] ?? 0,
            'smoke_only' => $isComponent && ($references[$name] ?? 0) > 0 && ($behavioural[$name] ?? 0) === 0,
        ];
    }

    usort($components, static function (array $a, array $b): int {
        return [$a['behavioral_tests'], -$a['public_methods'], $a['name']]
            <=> [$b['behavioral_tests'], -$b['public_methods'], $b['name']];
    });

    $componentClasses = array_values(array_filter($components, static fn (array $c): bool => $c['kind'] === 'component-class'));
    $partials = array_values(array_filter($components, static fn (array $c): bool => $c['kind'] === 'partial-view'));

    return [
        'schema' => LC_SCHEMA_VERSION,
        'generated_at' => gmdate('c'),
        'app' => lc_app_coverage($clover),
        'totals' => [
            'files' => count($components),
            'component_classes' => count($componentClasses),
            'partial_views' => count($partials),
            'public_methods' => array_sum(array_column($componentClasses, 'public_methods')),
            'executable_lines' => array_sum(array_column($componentClasses, 'executable_lines')),
            'references' => array_sum(array_column($componentClasses, 'references')),
            'behavioral_tests' => array_sum(array_column($componentClasses, 'behavioral_tests')),
            'components_without_behavioral_tests' => count(array_filter(
                $componentClasses,
                static fn (array $c): bool => $c['behavioral_tests'] === 0,
            )),
        ],
        'components' => $components,
    ];
}

function lc_relative_path(string $path, string $root): string
{
    $root = rtrim(str_replace('\\', '/', $root), '/');
    $path = str_replace('\\', '/', $path);

    return str_starts_with($path, $root.'/') ? substr($path, strlen($root) + 1) : $path;
}

/**
 * The human-readable section printed by `scripts/coverage-report.sh`.
 *
 * @param  array<string, mixed>  $report
 */
function lc_render_text(array $report): string
{
    $out = [];
    $components = $report['components'];
    $totals = $report['totals'];
    $classes = array_values(array_filter($components, static fn (array $c): bool => $c['kind'] === 'component-class'));
    $partials = array_values(array_filter($components, static fn (array $c): bool => $c['kind'] === 'partial-view'));

    $out[] = 'Blade component logic (outside coverage denominator): '
        .$totals['executable_lines'].' executable lines across '.$totals['component_classes'].' component classes'
        .' (+ '.$totals['partial_views'].' partial views)';
    $out[] = '';
    $out[] = 'Blade attribution: NOT mappable with stock pcov/PHPUnit —';
    $out[] = '  Livewire test mode compiles views per-worker to hashed';
    $out[] = '  storage/framework/views/test_N/ paths; --coverage-filter on the';
    $out[] = '  compiled dir yields 0.0% per file (verified 2026-10-08).';
    $out[] = '  Component behaviour IS executed by Livewire::test(...) suites;';
    $out[] = '  only the measurement is blind.';
    $out[] = '';
    $out[] = '=== Livewire behavioral coverage (issue #2048 — informational) ===';
    $out[] = '';
    $out[] = 'Worst first (fewest behavioural tests, then most public methods):';
    $out[] = '';
    $out[] = sprintf('%-44s %8s %8s %8s %s', 'COMPONENT', 'METHODS', 'REFS', 'BEHAV', 'KIND');
    $out[] = str_repeat('-', 44 + 1 + 8 + 1 + 8 + 1 + 8 + 1 + 15);

    foreach ($components as $component) {
        $out[] = sprintf(
            '%-44s %8d %8d %8d %s',
            $component['name'],
            $component['public_methods'],
            $component['references'],
            $component['behavioral_tests'],
            $component['kind'],
        );
    }

    $out[] = '';
    $out[] = sprintf(
        'Totals: %d component classes, %d partial views, %d public methods, %d attributed test references, %d behavioural tests.',
        $totals['component_classes'],
        $totals['partial_views'],
        $totals['public_methods'],
        $totals['references'],
        $totals['behavioral_tests'],
    );
    $out[] = 'BEHAV = distinct attributed test blocks that assert a database row, an event, or an error.';
    $out[] = 'REFS = distinct attributed test blocks (literal component name, dataset row, or file-local helper).';

    $untested = array_values(array_filter(
        $classes,
        static fn (array $c): bool => $c['behavioral_tests'] === 0,
    ));

    $out[] = '';
    $out[] = 'Components with no behavioural test: '.count($untested).' of '.$totals['component_classes'];

    foreach ($untested as $component) {
        $out[] = sprintf(
            '  - %s (%d public methods; %d attributed references, 0 behavioural)',
            $component['name'],
            $component['public_methods'],
            $component['references'],
        );
    }

    $out[] = '';
    $out[] = 'Partial views (attributed to parents, excluded from the untested denominator):';

    foreach ($partials as $partial) {
        $parentNames = $partial['parents'] === [] ? 'unresolved' : implode(', ', $partial['parents']);
        $covered = 'no';
        foreach ($classes as $class) {
            if (in_array($class['name'], $partial['parents'], true) && $class['behavioral_tests'] > 0) {
                $covered = 'yes';

                break;
            }
        }
        $out[] = sprintf('  - %s -> %s (parent has behavioural tests: %s)', $partial['name'], $parentNames, $covered);
    }

    $out[] = '';

    return implode("\n", $out);
}

/**
 * Markdown summary posted on the PR (issue #2048 owner decision #6).
 *
 * @param  array<string, mixed>  $report
 */
function lc_render_markdown(array $report): string
{
    $totals = $report['totals'];
    $classes = array_values(array_filter($report['components'], static fn (array $c): bool => $c['kind'] === 'component-class'));
    $untested = array_values(array_filter($classes, static fn (array $c): bool => $c['behavioral_tests'] === 0));
    usort($classes, static fn (array $a, array $b): int => [$a['behavioral_tests'], -$a['public_methods']] <=> [$b['behavioral_tests'], -$b['public_methods']]);

    $lines = [];
    $lines[] = '<!-- livewire-coverage-report -->';
    $lines[] = '## Livewire behavioural coverage (issue #2048)';
    $lines[] = '';
    $lines[] = '| Metric | Value |';
    $lines[] = '|---|---:|';
    $lines[] = '| Component classes | '.$totals['component_classes'].' |';
    $lines[] = '| Partial views (attributed to parents) | '.$totals['partial_views'].' |';
    $lines[] = '| Public methods | '.$totals['public_methods'].' |';
    $lines[] = '| Attributed test references | '.$totals['references'].' |';
    $lines[] = '| Behavioural tests | '.$totals['behavioral_tests'].' |';
    $lines[] = '| Components with no behavioural test | '.$totals['components_without_behavioral_tests'].' |';
    $lines[] = '';
    $lines[] = 'A test is **behavioural** when it is attributed to the component (`Livewire::test(\'name\')`, either separator, or a dataset that names it) **and** asserts a database row, a dispatched event, or an error/validation outcome. `assertOk()`/`assertStatus(200)` alone is smoke.';
    $lines[] = '';
    $lines[] = '### Components with no behavioural test';
    $lines[] = '';

    if ($untested === []) {
        $lines[] = 'None — every component class has at least one behavioural test.';
    } else {
        $lines[] = '| Component | Public methods | Attributed refs |';
        $lines[] = '|---|---:|---:|';

        foreach ($untested as $component) {
            $lines[] = '| `'.$component['name'].'` | '.$component['public_methods'].' | '.$component['references'].' |';
        }
    }

    $lines[] = '';
    $lines[] = '### Lowest behavioural counts';
    $lines[] = '';
    $lines[] = '| Component | Methods | Refs | Behavioural |';
    $lines[] = '|---|---:|---:|---:|';

    foreach (array_slice($classes, 0, 10) as $component) {
        $lines[] = '| `'.$component['name'].'` | '.$component['public_methods'].' | '.$component['references'].' | '.$component['behavioral_tests'].' |';
    }

    $lines[] = '';
    $lines[] = '_Informational for the whole tree; blocking only for components added or changed by this PR (at least one behavioural test each)._';
    $lines[] = '';

    return implode("\n", $lines);
}

/**
 * @param  list<string>  $argv
 */
function lc_main(array $argv): int
{
    $options = ['root' => dirname(__DIR__), 'json' => null, 'markdown' => null, 'clover' => null];

    foreach (array_slice($argv, 1) as $argument) {
        if (preg_match('/^--(root|json|markdown|clover)=(.*)$/', $argument, $match) === 1) {
            $options[$match[1]] = $match[2];
        }
    }

    $report = lc_analyze($options['root'], $options['clover']);

    echo lc_render_text($report)."\n";

    if ($options['json'] !== null) {
        file_put_contents(
            $options['json'],
            json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n",
        );
        echo 'JSON report: '.$options['json']."\n";
    }

    if ($options['markdown'] !== null) {
        file_put_contents($options['markdown'], lc_render_markdown($report)."\n");
    }

    return 0;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    exit(lc_main($argv));
}
