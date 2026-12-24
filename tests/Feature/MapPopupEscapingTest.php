<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Issue #2125 — Leaflet 1.9.4 renders `bindPopup()` / `bindTooltip()` input as
 * raw HTML (CVE-2025-69993 / GHSA-h5cx-hfj5-x8v3). The owner accepted app-side
 * escaping as the control (option A) instead of a plain 2.0-beta migration,
 * which still assigns `innerHTML`. This static guard makes that control
 * enforceable: every sink under `resources/js/` must route its content through
 * `escapeHtml()`.
 *
 * Callback-bound popups (`bindPopup(() => this.builder(props))`, used by
 * map-dashboard) are resolved to the builder method in the same file; a direct
 * argument is checked in place. Inside either, every `${…}` interpolation must
 * be escaped, a numeric formatter (`this.fa` / `Number` / `.toFixed`), or a
 * literal/ternary of those. A new raw field — the actual stored-XSS
 * regression — fails the suite.
 *
 * Static source scan: no database, no Node.
 */
final class MapPopupEscapingTest extends TestCase
{
    private const SINK = '/\G(bindPopup|bindTooltip)\s*\(/';

    public function test_every_popup_sink_routes_through_escape_html(): void
    {
        $problems = [];
        $sinks = 0;

        foreach (File::allFiles(base_path('resources/js')) as $file) {
            if (! str_ends_with($file->getFilename(), '.js')) {
                continue;
            }

            $path = $this->relativePath($file->getPathname());
            $code = File::get($file->getPathname());

            foreach ($this->sinkCalls($code) as [$method, $offset, $argument]) {
                $sinks++;
                $line = substr_count(substr($code, 0, $offset), "\n") + 1;
                $location = "{$path}:{$line} → {$method}()";

                $sources = $this->contentSources($code, $argument);

                if ($sources === []) {
                    $problems[] = "{$location}: منبع محتوای popup قابل ردیابی نیست ({$argument})";

                    continue;
                }

                foreach ($sources as [$kind, $source]) {
                    $trimmed = trim($source);

                    if ($kind === 'direct'
                        && preg_match('/^(?:this\.)?escapeHtml\s*\(/', $trimmed) !== 1
                        && ! str_contains($trimmed, '`')) {
                        $problems[] = "{$location}: آرگومان مستقیم از escapeHtml عبور نمی‌کند → {$trimmed}";

                        continue;
                    }

                    foreach ($this->interpolations($source) as $expression) {
                        if (! $this->isEscapedOrSafe($expression)) {
                            $problems[] = "{$location}: interpolation بدون escapeHtml → \${$expression}";
                        }
                    }
                }
            }
        }

        // Non-zero guards against a broken scan (renamed dir, changed regex).
        // #2436 consolidated the region heat-marker popup into the polygon
        // popup, leaving four legitimate sinks under resources/js/.
        expect($sinks)->toBeGreaterThanOrEqual(4, 'هیچ sinkای در resources/js پیدا نشد — اسکن بی‌اثر شده.');

        expect($problems)->toBe([], implode("\n", array_merge(
            ['sinkهای Leaflet که محتوایشان escape نشده (CVE-2025-69993):'],
            $problems,
        )));
    }

    /**
     * Return every real `bindPopup` / `bindTooltip` call as
     * `[method, offset, argument]`, skipping comments and string literals.
     *
     * @return list<array{0: string, 1: int, 2: string}>
     */
    private function sinkCalls(string $code): array
    {
        $calls = [];
        $length = strlen($code);
        $i = 0;

        while ($i < $length) {
            $char = $code[$i];

            if ($char === "'" || $char === '"' || $char === '`') {
                $i = $this->skipString($code, $i) + 1;

                continue;
            }

            if ($char === '/' && ($code[$i + 1] ?? '') === '/') {
                $i = $this->skipLineComment($code, $i) + 1;

                continue;
            }

            if ($char === '/' && ($code[$i + 1] ?? '') === '*') {
                $i = $this->skipBlockComment($code, $i) + 1;

                continue;
            }

            if (preg_match(self::SINK, $code, $match, 0, $i) === 1) {
                $open = $i + strlen($match[0]) - 1;
                $close = $this->matchingDelimiter($code, $open, '(', ')');

                if ($close !== null) {
                    $calls[] = [$match[1], $i, substr($code, $open + 1, $close - $open - 1)];
                    $i = $close + 1;

                    continue;
                }
            }

            $i++;
        }

        return $calls;
    }

    /**
     * Resolve a sink argument to the source(s) that actually build the HTML.
     *
     * @return list<array{0: 'direct'|'body', 1: string}>
     */
    private function contentSources(string $code, string $argument): array
    {
        $argument = trim($argument);

        // Callback-bound popup: `() => this.builder(props)` / `function () { … }`.
        if (str_contains($argument, '=>') || preg_match('/\bfunction\b/', $argument) === 1) {
            preg_match_all('/\bthis\.([A-Za-z_$][\w$]*)\s*\(/', $argument, $matches);

            $sources = [];

            foreach (array_unique($matches[1] ?? []) as $name) {
                $body = $this->methodBody($code, $name);

                if ($body !== null) {
                    $sources[] = ['body', $body];
                }
            }

            // An inline template literal in the callback is content too.
            if ($sources === [] && str_contains($argument, '`')) {
                $sources[] = ['direct', $argument];
            }

            return $sources;
        }

        // A direct call to a named builder: resolve its body.
        if (preg_match('/^(?:this\.)?([A-Za-z_$][\w$]*)\s*\(/', $argument, $match) === 1) {
            $name = $match[1];

            if ($name !== 'escapeHtml') {
                $body = $this->methodBody($code, $name);

                if ($body !== null) {
                    return [['body', $body]];
                }
            }
        }

        return [['direct', $argument]];
    }

    private function methodBody(string $code, string $name): ?string
    {
        $pattern = '/(?:^|\n)\s*(?:async\s+)?'.preg_quote($name, '/').'\s*\([^)]*\)\s*\{/';

        if (preg_match($pattern, $code, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $open = $match[0][1] + strlen($match[0][0]) - 1;
        $close = $this->matchingDelimiter($code, $open, '{', '}');

        if ($close === null) {
            return null;
        }

        return substr($code, $open + 1, $close - $open - 1);
    }

    /**
     * Every `${…}` expression inside backtick template literals.
     *
     * @return list<string>
     */
    private function interpolations(string $source): array
    {
        $expressions = [];
        $length = strlen($source);

        for ($i = 0; $i < $length; $i++) {
            if ($source[$i] === '`') {
                $i = $this->readTemplate($source, $i, $expressions);
            }
        }

        return $expressions;
    }

    /**
     * @param  list<string>  $expressions
     */
    private function readTemplate(string $source, int $start, array &$expressions): int
    {
        $length = strlen($source);

        for ($i = $start + 1; $i < $length; $i++) {
            if ($source[$i] === '\\') {
                $i++;

                continue;
            }

            if ($source[$i] === '`') {
                return $i;
            }

            if ($source[$i] === '$' && ($source[$i + 1] ?? '') === '{') {
                $close = $this->matchingDelimiter($source, $i + 1, '{', '}');

                if ($close === null) {
                    return $length - 1;
                }

                $expressions[] = substr($source, $i + 2, $close - $i - 2);
                $i = $close;
            }
        }

        return $length - 1;
    }

    /**
     * Escaped content, numeric formatting, or a literal/ternary of those.
     */
    private function isEscapedOrSafe(string $expression): bool
    {
        $expression = trim($expression);

        if ($expression === '') {
            return true;
        }

        if (preg_match('/^(?:this\.)?escapeHtml\s*\(/', $expression) === 1) {
            return true;
        }

        if (preg_match('/^this\.fa\s*\(/', $expression) === 1) {
            return true;
        }

        if (preg_match('/^Number\s*\(/', $expression) === 1) {
            return true;
        }

        if (preg_match('/^[A-Za-z_$][\w$]*(?:\.[A-Za-z_$][\w$]*)*\??\.toFixed\s*\(\s*\d+\s*\)$/', $expression) === 1) {
            return true;
        }

        if (preg_match('/^(?:\'[^\']*\'|"[^"]*"|\d+(?:\.\d+)?|null|undefined|true|false)$/u', $expression) === 1) {
            return true;
        }

        $ternary = $this->splitTernary($expression);

        if ($ternary !== null) {
            return $this->isEscapedOrSafe($ternary[0]) && $this->isEscapedOrSafe($ternary[1]);
        }

        $sum = $this->splitTopLevel($expression, '+');

        if (count($sum) > 1) {
            foreach ($sum as $operand) {
                if (! $this->isEscapedOrSafe($operand)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Split `cond ? a : b` into `[a, b]`; `?.` and `??` are not ternaries.
     *
     * @return array{0: string, 1: string}|null
     */
    private function splitTernary(string $expression): ?array
    {
        $depth = 0;
        $question = null;
        $nested = 0;
        $length = strlen($expression);

        for ($i = 0; $i < $length; $i++) {
            $char = $expression[$i];

            if ($char === "'" || $char === '"' || $char === '`') {
                $i = $this->skipString($expression, $i);

                continue;
            }

            if (str_contains('([{', $char)) {
                $depth++;

                continue;
            }

            if (str_contains(')]}', $char)) {
                $depth--;

                continue;
            }

            if ($depth !== 0) {
                continue;
            }

            if ($char === '?') {
                if (($expression[$i + 1] ?? '') === '.' || ($expression[$i + 1] ?? '') === '?') {
                    continue;
                }

                if (($expression[$i - 1] ?? '') === '?') {
                    continue;
                }

                if ($question === null) {
                    $question = $i;
                    $nested = 1;
                } else {
                    $nested++;
                }

                continue;
            }

            if ($char === ':' && $question !== null) {
                $nested--;

                if ($nested === 0) {
                    return [
                        substr($expression, $question + 1, $i - $question - 1),
                        substr($expression, $i + 1),
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function splitTopLevel(string $expression, string $delimiter): array
    {
        $parts = [];
        $start = 0;
        $depth = 0;
        $length = strlen($expression);

        for ($i = 0; $i < $length; $i++) {
            $char = $expression[$i];

            if ($char === "'" || $char === '"' || $char === '`') {
                $i = $this->skipString($expression, $i);

                continue;
            }

            if (str_contains('([{', $char)) {
                $depth++;

                continue;
            }

            if (str_contains(')]}', $char)) {
                $depth--;

                continue;
            }

            if ($depth !== 0 || $char !== $delimiter) {
                continue;
            }

            if ($delimiter === '+') {
                if (($expression[$i + 1] ?? '') === '+' || ($expression[$i + 1] ?? '') === '=') {
                    continue;
                }

                if (($expression[$i - 1] ?? '') === '+') {
                    continue;
                }
            }

            $parts[] = substr($expression, $start, $i - $start);
            $start = $i + 1;
        }

        $parts[] = substr($expression, $start);

        return $parts;
    }

    private function matchingDelimiter(string $code, int $open, string $openChar, string $closeChar): ?int
    {
        $depth = 0;
        $length = strlen($code);

        for ($i = $open; $i < $length; $i++) {
            $char = $code[$i];

            if ($char === "'" || $char === '"' || $char === '`') {
                $i = $this->skipString($code, $i);

                continue;
            }

            if ($char === '/' && ($code[$i + 1] ?? '') === '/') {
                $i = $this->skipLineComment($code, $i);

                continue;
            }

            if ($char === '/' && ($code[$i + 1] ?? '') === '*') {
                $i = $this->skipBlockComment($code, $i);

                continue;
            }

            if ($char === $openChar) {
                $depth++;
            } elseif ($char === $closeChar) {
                $depth--;

                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    private function skipString(string $code, int $start): int
    {
        $quote = $code[$start];
        $length = strlen($code);

        for ($i = $start + 1; $i < $length; $i++) {
            if ($code[$i] === '\\') {
                $i++;

                continue;
            }

            if ($code[$i] === $quote) {
                return $i;
            }
        }

        return $length - 1;
    }

    private function skipLineComment(string $code, int $start): int
    {
        $end = strpos($code, "\n", $start);

        return $end === false ? strlen($code) - 1 : $end;
    }

    private function skipBlockComment(string $code, int $start): int
    {
        $end = strpos($code, '*/', $start + 2);

        return $end === false ? strlen($code) - 1 : $end + 1;
    }

    private function relativePath(string $path): string
    {
        return ltrim(str_replace(base_path(), '', $path), DIRECTORY_SEPARATOR);
    }
}
