<?php

use App\Support\ContractFixtures\ContractFixtureDeletionPlanner;

function cleanupPlannerForeignKeys(): array
{
    return [
        ['name' => 'uu_user_fk', 'source_table' => 'user_units', 'source_columns' => ['user_id'], 'target_table' => 'users', 'target_columns' => ['id'], 'on_delete' => 'c'],
        ['name' => 'uu_unit_fk', 'source_table' => 'user_units', 'source_columns' => ['unit_id'], 'target_table' => 'units', 'target_columns' => ['id'], 'on_delete' => 'c'],
        ['name' => 'users_n_code_fk', 'source_table' => 'users', 'source_columns' => ['n_code'], 'target_table' => 'persons', 'target_columns' => ['n_code'], 'on_delete' => 'r'],
        ['name' => 'persons_t_id_fk', 'source_table' => 'persons', 'source_columns' => ['t_id'], 'target_table' => 'tahsils', 'target_columns' => ['id'], 'on_delete' => 'r'],
        ['name' => 'persons_u_id_foreign_units', 'source_table' => 'persons', 'source_columns' => ['u_id'], 'target_table' => 'units', 'target_columns' => ['id'], 'on_delete' => 'n'],
        ['name' => 'units_parent_fk', 'source_table' => 'units', 'source_columns' => ['parent_id'], 'target_table' => 'units', 'target_columns' => ['id'], 'on_delete' => 'r'],
    ];
}

it('derives reverse dependency order from FK edges and self-references', function () {
    $resources = [
        ['type' => 'tahsil', 'id' => '1'],
        ['type' => 'unit', 'id' => '10'],
        ['type' => 'unit', 'id' => '11'],
        ['type' => 'person', 'id' => '20'],
        ['type' => 'account', 'id' => '30'],
        ['type' => 'membership', 'id' => '40'],
    ];
    $rows = [
        'tahsil:1' => ['id' => '1'],
        'unit:10' => ['id' => '10', 'parent_id' => null],
        'unit:11' => ['id' => '11', 'parent_id' => '10'],
        'person:20' => ['id' => '20', 'n_code' => '9900000001', 't_id' => '1', 'u_id' => '11'],
        'account:30' => ['id' => '30', 'n_code' => '9900000001'],
        'membership:40' => ['id' => '40', 'user_id' => '30', 'unit_id' => '11'],
    ];

    $plan = (new ContractFixtureDeletionPlanner)->plan($resources, cleanupPlannerForeignKeys(), $rows);

    expect(array_map(
        static fn (array $resource): string => $resource['type'].':'.$resource['id'],
        $plan,
    ))->toBe([
        'membership:40',
        'account:30',
        'person:20',
        'unit:11',
        'unit:10',
        'tahsil:1',
    ]);
});

it('returns only the exact manifest resource IDs', function () {
    $resources = [
        ['type' => 'unit', 'id' => '10'],
        ['type' => 'tahsil', 'id' => '1'],
    ];
    $rows = [
        'unit:10' => ['id' => '10', 'parent_id' => null],
        'unit:999' => ['id' => '999', 'parent_id' => null],
        'tahsil:1' => ['id' => '1'],
        'tahsil:999' => ['id' => '999'],
    ];

    $plan = (new ContractFixtureDeletionPlanner)->plan($resources, cleanupPlannerForeignKeys(), $rows);

    expect($plan)->toHaveCount(2)
        ->and(array_column($plan, 'id'))->toContain('10', '1')
        ->and(array_column($plan, 'id'))->not->toContain('999');
});

it('rejects a cyclic FK dependency before any deletion', function () {
    $resources = [
        ['type' => 'unit', 'id' => '10'],
        ['type' => 'unit', 'id' => '11'],
    ];
    $rows = [
        'unit:10' => ['id' => '10', 'parent_id' => '11'],
        'unit:11' => ['id' => '11', 'parent_id' => '10'],
    ];

    expect(fn () => (new ContractFixtureDeletionPlanner)->plan($resources, cleanupPlannerForeignKeys(), $rows))
        ->toThrow(RuntimeException::class, 'cycle');
});

it('rejects duplicate resources and missing row data', function () {
    $planner = new ContractFixtureDeletionPlanner;
    $fk = cleanupPlannerForeignKeys();

    expect(fn () => $planner->plan([
        ['type' => 'unit', 'id' => '10'],
        ['type' => 'unit', 'id' => '10'],
    ], $fk, ['unit:10' => ['id' => '10', 'parent_id' => null]]))
        ->toThrow(RuntimeException::class, 'duplicate');

    expect(fn () => $planner->plan(
        [['type' => 'unit', 'id' => '10']],
        $fk,
        [],
    ))->toThrow(RuntimeException::class, 'missing');
});
