#!/usr/bin/env bash
# Coverage reporting entrypoint (issues #865, #1045, #2048).
# Usage: bash scripts/coverage-report.sh [--clover coverage.xml] [--json out.json] [--markdown out.md]
#
# Non-blocking by design: this script REPORTS, it never gates. It always
# exits 0 unless its own inputs are missing (wrong invocation), so the
# `coverage-report` CI job can never turn red on a measurement change.
#
# What it reports:
#   1. The app/ denominator number (lines covered / valid, from the Clover
#      file CI's `test` job already produces) — the baseline every later
#      decision depends on.
#   2. The Blade component executable-line count (static measure of the logic
#      that lives outside the coverage denominator), with the parser #2048
#      fixed to accept BOTH Livewire 4 SFC forms (`return new class` and the
#      official `new class extends Component`).
#   3. The attribution verdict: whether compiled-Blade coverage can be mapped
#      back to source with stock pcov/PHPUnit. (Verified 2026-10-08: NO —
#      Livewire test mode compiles views per-worker under hashed
#      storage/framework/views/test_N/ paths, so `--coverage-filter` on the
#      compiled dir reports 0.0% per file and inflates the denominator with
#      dead copies. See issue #865's expert review.)
#   4. The per-component behavioural table for resources/views/livewire
#      (issue #2048, replacing #1045's reference count): component classes vs
#      partial views, public methods, distinct attributed test blocks, and how
#      many of those assert a real outcome (database row, event, error).
#      Partial views are attributed to their parents and excluded from the
#      "no behavioural test" denominator.
#
# The hard `--min=80` gate is deliberately untouched: changing it before a
# real total exists is out of scope (locked decision in #865's git review).
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1

CLOVER="coverage.xml"
JSON=""
MARKDOWN=""
while [ $# -gt 0 ]; do
    case "$1" in
        --clover=*) CLOVER="${1#--clover=}" ;;
        --clover) shift; CLOVER="${1:-coverage.xml}" ;;
        --json=*) JSON="${1#--json=}" ;;
        --json) shift; JSON="${1:-livewire-coverage.json}" ;;
        --markdown=*) MARKDOWN="${1#--markdown=}" ;;
        --markdown) shift; MARKDOWN="${1:-livewire-coverage.md}" ;;
    esac
    shift
done

echo "=== Coverage report (issue #865 — informational, non-blocking) ==="
echo ""

# 1. app/ denominator from the Clover report.
if [ -f "$CLOVER" ]; then
    METRICS=$(grep -o '<metrics files="[0-9]*"[^/]*/>' "$CLOVER" | head -1)
    if [ -n "$METRICS" ]; then
        STATEMENTS=$(echo "$METRICS" | grep -o 'statements="[0-9]*"' | head -1 | grep -o '[0-9]*')
        COVERED=$(echo "$METRICS" | grep -o 'coveredstatements="[0-9]*"' | head -1 | grep -o '[0-9]*')
        if [ -n "$STATEMENTS" ] && [ "$STATEMENTS" -gt 0 ] 2>/dev/null; then
            PCT=$(php -r "printf('%.2f', 100 * $COVERED / $STATEMENTS);")
            echo "app/ coverage: ${PCT}% (${COVERED}/${STATEMENTS} statements)"
        else
            echo "app/ coverage: could not parse statement counts from $CLOVER"
        fi
    else
        echo "app/ coverage: no project-level <metrics> in $CLOVER"
    fi
else
    echo "app/ coverage: no clover file at $CLOVER (run the suite with --coverage-clover first)"
fi
echo ""

# 2–4. Blade line count, attribution verdict and the behavioural component
#      table. All of it lives in one PHP analyzer so the JSON artifact, the
#      log and the guard share exactly one definition of "behavioural".
ANALYZER_ARGS=(--clover="$CLOVER")
if [ -n "$JSON" ]; then
    ANALYZER_ARGS+=(--json="$JSON")
fi
if [ -n "$MARKDOWN" ]; then
    ANALYZER_ARGS+=(--markdown="$MARKDOWN")
fi

if ! php scripts/livewire-coverage.php "${ANALYZER_ARGS[@]}"; then
    # The report must never fail the job: a broken analyzer prints a line and
    # the gate status below still runs.
    echo "livewire-coverage: analyzer failed; the component table is unavailable this run."
fi
echo ""

# Gate status (issue #865 — locked decision, untouched by #1045/#2048).
echo "Gate status: --min=80 on app/ unchanged (hard gate out of scope until a real total exists)."
echo "=== end coverage report ==="
exit 0
