<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Strict integer rule for numeric API FK columns (#2218, completing #2192).
 *
 * Laravel's `integer` rule is `filter_var($value, FILTER_VALIDATE_INT) !== false`.
 * `filter_var()` casts its input to string first, so `filter_var(true, …)`
 * returns `1`: a JSON `true` was accepted exactly like `1` on every numeric FK.
 * `exists` then matched row 1, and the controllers' loose
 * `in_array($validatedId, $accessibleIds)` matched `true` against any non-zero
 * id — a write-side unit-scope bypass that wrote into unit 1 (#2218).
 *
 * Only a real `int` or a string accepted by `FILTER_VALIDATE_INT` passes.
 * Booleans, floats, decimal/exponent strings, overflow strings and arrays are
 * rejected with the standard `validation.integer` message, so the 422 contract
 * for legitimate ids (int or integer string) is unchanged. Use this in place of
 * `integer`, before `exists`, on every numeric FK — not alongside it.
 */
final class StrictInteger implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_int($value)) {
            return;
        }

        // `is_string` is load-bearing: `filter_var(true, …)` would cast to "1".
        if (is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false) {
            return;
        }

        $fail('validation.integer')->translate();
    }
}
