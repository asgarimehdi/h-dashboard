# Laravel Fixture Adapter Overlay

`laravel-current-core-v1.json` contains only synthetic data required by the current Laravel persistence model. It is intentionally separate from the language-independent fixture in the `h-dashboard/contracts` repository.

## Contents

- One Person profile for every Account alias in the shared fixture.
- A unique 10-digit synthetic `n_code` per profile.
- Explicit first and last names.
- Explicit aliases for the required `tahsils`, `estekhdams`, `radifs`, and `semats` lookup rows.
- An explicit `person_unit` Unit alias. This is required because the current `persons.u_id` column is NOT NULL, including for Accounts with no `user_units` membership.

The lookup rows contain names, not database IDs. The future Builder must create or resolve only resources owned by its own Run, record every resulting ID in that Run manifest, and fail on an existing-key collision. It must not silently reuse arbitrary rows already present in the test database.

The 10-digit codes in the sample are synthetic examples, not a reserved production range. Before insertion, the future Builder must check for collisions in the dedicated test database and fail safely rather than reusing an existing Person.

## Validation

The `LaravelOverlayValidator` validates the JSON shape, exact Account coverage, unique 10-digit codes, required names, lookup references, and Person Unit references without opening a database connection.

## Prepare command

The command requires both files explicitly:

```bash
php artisan contract-fixtures:prepare \
  --fixture=/path/to/core-mvp-v1.json \
  --laravel-overlay=tests/fixtures/adapters/laravel-current-core-v1.json \
  --confirm-test-environment
```

The command refuses to create a Run if the shared fixture has validation errors, requests adapter capabilities that are still unsupported, or the Laravel overlay is invalid.

No Person, User, Unit, lookup, Role, or Permission rows are created by validation or by the current Prepare command. Database fixture construction is a later, separately reviewed step.
