import { describe, expect, it } from 'vitest';
import { evaluateValidationGate } from '../../scripts/contract-validate-gate.mjs';

function baseSummary(overrides = {}) {
    return {
        fixture_aliases: 33,
        contract_cases: 67,
        e2e_cases: 6,
        bound_operations: 8,
        missing_operations: ['records.get'],
        invalid_bindings: [],
        mode: 'validation-only',
        ...overrides,
    };
}

function baseBaseline(overrides = {}) {
    return {
        schema_version: '1.0.0',
        exit_code: 2,
        fixture_aliases: 33,
        contract_cases: 67,
        e2e_cases: 6,
        bound_operations: 8,
        invalid_bindings: 0,
        missing_operations: ['records.get'],
        ...overrides,
    };
}

function evaluate({ summary = baseSummary(), exitCode = 2, baseline = baseBaseline() } = {}) {
    return evaluateValidationGate({ summary, exitCode, baseline });
}

describe('contract validation gate', () => {
    it('accepts the documented baseline gap', () => {
        expect(evaluate()).toEqual({ ok: true, errors: [] });
    });

    it('accepts a fully bound suite when the baseline records exit 0', () => {
        const result = evaluate({
            summary: baseSummary({ missing_operations: [] }),
            exitCode: 0,
            baseline: baseBaseline({ missing_operations: [], exit_code: 0 }),
        });

        expect(result).toEqual({ ok: true, errors: [] });
    });

    it('fails when a new operation is unbound', () => {
        const result = evaluate({
            summary: baseSummary({ missing_operations: ['records.get', 'records.create'] }),
        });

        expect(result.ok).toBe(false);
        expect(result.errors.join('\n')).toContain('New unbound contract operations: records.create');
    });

    it('fails when an operation is newly bound but the baseline was not updated', () => {
        const result = evaluate({ summary: baseSummary({ missing_operations: [] }), exitCode: 0 });

        expect(result.ok).toBe(false);
        expect(result.errors.join('\n')).toContain('Operations are no longer missing: records.get');
    });

    it('fails on invalid bindings even when the missing set matches', () => {
        const result = evaluate({
            summary: baseSummary({ invalid_bindings: [{ operation: 'auth.me', issues: ['bad'] }] }),
        });

        expect(result.ok).toBe(false);
        expect(result.errors.join('\n')).toContain('invalid_bindings must be empty');
    });

    it('fails when the exit code disagrees with the summary', () => {
        const result = evaluate({ exitCode: 0 });

        expect(result.ok).toBe(false);
        expect(result.errors.join('\n')).toContain('exited 0 but its summary implies 2');
    });

    it('fails when the exit code is outside the accepted pair', () => {
        const result = evaluate({ exitCode: 1 });

        expect(result.ok).toBe(false);
        expect(result.errors.join('\n')).toContain('exited 1; only 0 (complete) and 2 (documented gap)');
    });

    it('fails when fixture or scenario counts drift', () => {
        const result = evaluate({ summary: baseSummary({ contract_cases: 68 }) });

        expect(result.ok).toBe(false);
        expect(result.errors.join('\n')).toContain('summary.contract_cases is 68; baseline records 67');
    });

    it('fails when the summary is not a validation-only object', () => {
        expect(evaluate({ summary: [] }).ok).toBe(false);
        expect(evaluate({ summary: baseSummary({ mode: 'run' }) }).errors.join('\n')).toContain(
            'expected "validation-only"',
        );
    });

    it('fails when the baseline itself is malformed', () => {
        const result = evaluate({ baseline: baseBaseline({ missing_operations: null }) });

        expect(result.ok).toBe(false);
        expect(result.errors.join('\n')).toContain('baseline.missing_operations must be an array');
    });
});
