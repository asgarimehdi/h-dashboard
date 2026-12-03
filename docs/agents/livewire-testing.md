# Livewire Behavioural Coverage (issue #2048)

| Canonical repo: https://github.com/asgarimehdi/h-dashboard (base branch `beta`).
| Every clone of it is a fork — never hardcode a fork URL or branch, read
| `git remote -v` / `git branch --show-current` first.

`phpunit.xml` puts only `app/` in the coverage denominator. Every Livewire
component in this project is a **single-file Blade component** under
`resources/views/livewire/`, so its PHP logic is invisible to `--min=80` and to
the mutation shards (all three mutate `app/` only). #1045 added a visibility
report that counted *test references*; #2048 replaced that count with a
definition of **behavioural** coverage and added a per-PR ratchet.

## The definition (the machine contract)

A test is **behavioural for a component** when both are true:

1. **Attribution** — the test names the component:
   - `Livewire::test('tickets.inbox')` or `->test('tickets/inbox')` (both
     separators are accepted; the `⚡` SFC marker is stripped), **or**
   - the test consumes a dataset (`->with('readOnlyPages')`) whose rows name
     the component, **or**
   - the test calls a file-local helper that mounts the component
     (`revokedUnitsTab()` → `Livewire::test('units.index')`), followed one
     call-graph deep.
2. **Effect** — the test asserts an outcome, not just "did not throw":
   - **database**: `assertDatabaseHas/Missing/Count/Empty`,
     `assertSoftDeleted/NotSoftDeleted`, `assertModelExists/Missing`;
   - **event**: `assertDispatched/NotDispatched/NothingDispatched`,
     `assertEventDispatched/NotDispatched`;
   - **error/validation**: `assertForbidden`, `assertUnauthorized`,
     `assertNotFound`, `assertHasErrors`, `assertInvalid`,
     `assertSessionHasErrors`, `assertJsonValidationErrors`,
     `expectException`, `assertThrows`, or `assertStatus(4xx/5xx)`.

`assertOk()`, `assertStatus(200)`, `assertSee()`, `assertSet()` and
`assertRedirect()` are **smoke**, not behaviour. They prove the page rendered;
they do not prove the action did anything.

> This is the owner decision in #2048: a naming contract plus an effect
> assertion. A test that mounts a component and asserts nothing else is
> counted in `REFS` and explicitly *not* in `BEHAV`.

## Partial views

A Blade file with no `new class extends Component` is a **partial view**
(`hardware.table`, `tickets._comment-node`, `partials.unit-tree-picker`, …).
Partials run inside a parent component's tests and are never named by
`Livewire::test()`, so they are:

- excluded from the "no behavioural test" denominator, and
- attributed to the component class(es) that include them, transitively
  through other partials.

The report prints `partial -> parent(s)` and whether any parent has a
behavioural test. A partial is never counted as an untested component.

## Running the report

```bash
# Human table (plus the app/ denominator when coverage.xml exists).
bash scripts/coverage-report.sh

# CI shape: JSON artifact + sticky PR comment body.
bash scripts/coverage-report.sh \
    --clover=coverage.xml \
    --json=livewire-coverage.json \
    --markdown=livewire-coverage.md

# The analyzer alone (no bash wrapper).
php scripts/livewire-coverage.php --json=/tmp/livewire-coverage.json
```

`coverage-report.sh` is **informational and always exits 0**. The JSON schema
(`schema: 1`) has:

```json
{
  "schema": 1,
  "app": { "covered": 0, "statements": 0, "percent": 0.0 },
  "totals": {
    "files": 74, "component_classes": 55, "partial_views": 19,
    "public_methods": 424, "executable_lines": 0,
    "references": 0, "behavioral_tests": 0,
    "components_without_behavioral_tests": 0
  },
  "components": [
    {
      "name": "tickets.inbox", "file": "resources/views/livewire/tickets/⚡inbox.blade.php",
      "kind": "component-class", "parents": [],
      "public_methods": 23, "executable_lines": 0,
      "references": 0, "behavioral_tests": 0, "smoke_only": false
    }
  ]
}
```

`REFS` counts **distinct attributed test blocks**, not textual occurrences:
one test that mounts a component twice is one reference, and a dataset test
that runs against four components is one reference for each.

## The CI ratchet (owner decision #2)

- **Whole tree: informational.** The `coverage-report` job stays
  `continue-on-error: true`; a component with no behavioural test is a line in
  the report and a JSON field, never a red build.
- **Per pull request: blocking.** `livewire-test-guard` diffs
  `origin/<base>...HEAD -- resources/views/livewire` and requires **at least
  one behavioural test for every component class the PR adds or changes**.
  Partial views are skipped (covered through their parent). The job is
  PR-only because it needs a base ref, and checks out full history so the
  merge base is available.

```bash
# What CI runs.
php scripts/livewire-test-guard.php --base=origin/beta

# Local check of specific files.
php scripts/livewire-test-guard.php \
  --files=resources/views/livewire/tickets/⚡inbox.blade.php
```

Exit codes: `0` every changed component has one (or none changed), `1` at
least one does not, `2` the guard itself could not run.

## Baseline snapshot

Derived by running the analyzer on this tree. Re-derive with the command
above; never re-stamp a number you did not just produce.

- **Tree:** `beta @ 7b026171`, 2026-12-02, PHP 8.5.
- **Files:** 74 Blade files = **55 component classes + 19 partial views**.
- **Public methods:** 424.
- **Executable lines (class bodies):** 8,038 (token-anchored; both Livewire 4
  SFC syntaxes, including the three `⚡` files the old `return new class`
  parser counted as zero).
- **Attributed test references:** 1,789.
- **Behavioural tests:** 604.
- **Component classes with no behavioural test:** 9.

The nine smoke-only components are all read-only surfaces (dashboard, profile,
search, select-context, three maps views, two IT charts). They are the first
candidates when a read-path bug ships; they are **not** in the owner's
write/auth risk list, which is why #2048 does not add decorative tests to them.

### The 55 component classes

| Component | Public methods | Attributed refs | Behavioural tests |
|---|---:|---:|---:|
| `activity-log.index` | 8 | 26 | 1 |
| `auth.changepassword` | 2 | 21 | 15 |
| `auth.login` | 2 | 23 | 15 |
| `backup.index` | 5 | 14 | 1 |
| `dashboard` | 7 | 26 | 0 |
| `disease.create` | 10 | 37 | 20 |
| `disease.index` | 13 | 38 | 8 |
| `disease.manage` | 21 | 40 | 19 |
| `disease.patients` | 16 | 26 | 10 |
| `hardware.import-hardware.import-hardware` | 1 | 38 | 17 |
| `hardware.index` | 20 | 250 | 58 |
| `hr.dashboard` | 2 | 13 | 1 |
| `hr.org-chart` | 4 | 26 | 2 |
| `it.multi-gauge` | 1 | 11 | 0 |
| `it.network-traffic-chart` | 1 | 7 | 0 |
| `it.networks` | 2 | 15 | 3 |
| `it.wireless` | 3 | 18 | 3 |
| `it.zabbix-devices` | 15 | 27 | 3 |
| `kargozini.estekhdam` | 10 | 9 | 6 |
| `kargozini.import-persons.import-persons` | 1 | 33 | 14 |
| `kargozini.person` | 10 | 64 | 22 |
| `kargozini.radif` | 10 | 11 | 6 |
| `kargozini.semat` | 10 | 13 | 6 |
| `kargozini.tahsil` | 10 | 9 | 6 |
| `maintenance.index` | 13 | 30 | 13 |
| `map.map-dashboard` | 8 | 24 | 3 |
| `maps.county` | 4 | 12 | 1 |
| `maps.map` | 1 | 6 | 0 |
| `maps.point` | 3 | 18 | 1 |
| `maps.route` | 1 | 8 | 0 |
| `maps.route2` | 2 | 7 | 0 |
| `maps.unit` | 6 | 23 | 6 |
| `notifications.bell` | 5 | 9 | 3 |
| `permissions.index` | 9 | 17 | 13 |
| `profile.index` | 4 | 12 | 0 |
| `reports.advanced` | 11 | 32 | 1 |
| `reports.map-no-boundary` | 4 | 13 | 1 |
| `reports.persons` | 5 | 26 | 1 |
| `reports.todos` | 5 | 30 | 1 |
| `reports.units` | 6 | 14 | 1 |
| `roles.index` | 8 | 26 | 18 |
| `search.index` | 4 | 17 | 0 |
| `select-context` | 3 | 4 | 0 |
| `settings.index` | 9 | 21 | 2 |
| `tickets.create` | 8 | 45 | 29 |
| `tickets.inbox` | 23 | 151 | 88 |
| `tickets.monitoring` | 9 | 39 | 2 |
| `tickets.ticket-comments` | 13 | 42 | 25 |
| `todo.todo` | 13 | 83 | 53 |
| `tools.tools` | 4 | 25 | 15 |
| `unit.tree` | 10 | 41 | 2 |
| `units.chart` | 7 | 23 | 1 |
| `units.index` | 21 | 94 | 44 |
| `units.map` | 5 | 28 | 15 |
| `users.index` | 16 | 74 | 29 |

## Adding a behavioural test

The project rules for Feature tests still apply (`InteractsWithTestSetup`,
assert on the database, never on component status alone — see
[testing](testing.md)). A behavioural test is just a test that meets both
halves of the definition:

```php
public function test_cancel_disease_edit_leaves_the_row_untouched(): void
{
    ['user' => $user] = $this->createUserWithUnit(['manage_diseases']);
    $this->actingAs($user);

    $disease = Disease::factory()->create(['name_fa' => 'آنفلوانزا']);

    Livewire::test('disease.manage')
        ->call('editDisease', $disease->id)
        ->set('nameFa', 'نام ذخیره‌نشده')
        ->call('cancelDiseaseEdit')
        ->assertSet('editingDiseaseId', null);

    // The effect: the unsaved edit never reached the row.
    $this->assertDatabaseHas('diseases', [
        'id' => $disease->id,
        'name_fa' => 'آنفلوانزا',
    ]);
}
```

If a component is a pure read-only view, the honest test is usually a scope
or authorization assertion (`assertForbidden`, `assertDatabaseMissing`) — not
`assertOk()` dressed up as coverage.

## Limitations (read before trusting a number)

- **Static, not runtime.** The analyzer reads source; it does not execute
  tests. A test guarded by `if (false)` still counts. Mutation testing on
  `app/` remains the authority for `app/` code.
- **Attribution is lexical.** A component mounted through a variable that is
  not a dataset row falls back to every component named in the same test file
  (the generated-test pattern in `PagesRenderTest`). That can over-count
  `REFS` for a file with several unrelated component maps; it never turns a
  smoke test into `BEHAV`.
- **Helper depth is one call-graph level** (recursively up to three frames)
  and only for functions defined in the same test file. A helper in a shared
  trait that mounts a component is not followed.
- **Dataset attribution is file-local.** A dataset imported from another file
  is not resolved.
- **`executable_lines` is a size signal**, not a quality metric: it counts
  significant source lines in the class body, including punctuation-only
  lines. It exists to show how much logic sits outside the denominator.

## Out of scope

Adding or migrating to Volt, changing component architecture to make testing
easier, lowering the `--min=80` or mutation thresholds, and adding tests that
only raise a percentage. See #2048's issue body and the owner decision.
