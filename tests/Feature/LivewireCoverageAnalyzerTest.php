<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

require_once __DIR__.'/../../scripts/livewire-coverage.php';

/**
 * Issue #2048 — the parser and the behavioural classifier that the report,
 * the JSON artifact and the CI ratchet all share.
 *
 * These are fixture tests: the expected values are hand-written, so a parser
 * that silently stops recognising the official Livewire 4 syntax, counts a
 * partial as a component, or calls `assertOk()` behavioural fails here
 * before it can make a green report lie.
 */
class LivewireCoverageAnalyzerTest extends TestCase
{
    public function test_both_livewire_4_single_file_component_syntaxes_are_component_classes(): void
    {
        $returnForm = "<?php\n\nreturn new class extends Component\n{\n    public function save(): void\n    {\n    }\n};\n?>";

        $officialForm = "<?php\n\nnew class extends Component\n{\n    public function save(): void\n    {\n    }\n};\n?>";

        foreach (['return form' => $returnForm, 'official form' => $officialForm] as $label => $source) {
            $info = \lc_component_info($source);

            $this->assertSame('component-class', $info['kind'], "{$label} was not recognised as a component class");
            $this->assertSame(1, $info['public_methods'], "{$label} public-method count drifted");
            $this->assertGreaterThan(0, $info['executable_lines'], "{$label} was counted as zero executable lines");
        }
    }

    public function test_a_blade_file_without_an_anonymous_class_is_a_partial_view(): void
    {
        $info = \lc_component_info("<div>{{ \$slot }}</div>\n");

        $this->assertSame('partial-view', $info['kind']);
        $this->assertSame(0, $info['public_methods']);
        $this->assertSame(0, $info['executable_lines']);
    }

    public function test_executable_lines_include_punctuation_only_lines_inside_the_class_body(): void
    {
        $source = "<?php\nnew class extends Component\n{\n    public function save(): void\n    {\n        \$x = 1;\n    }\n};\n?>";

        // Lines counted: the method signature, its opening brace, the body
        // statement, and its closing brace. The class braces themselves and
        // the declaration are outside the body.
        $this->assertSame(4, \lc_component_info($source)['executable_lines']);
    }

    public function test_public_methods_are_counted_through_modifiers(): void
    {
        $source = "<?php\nnew class extends Component\n{\n    public function a(): void {}\n    public static function b(): void {}\n    final public function c(): void {}\n    private function hidden(): void {}\n    protected function alsoHidden(): void {}\n};";

        $this->assertSame(3, \lc_component_info($source)['public_methods']);
    }

    public function test_a_database_event_or_error_assertion_makes_a_test_behavioural(): void
    {
        $cases = [
            'database' => "test('x', function () { \$this->assertDatabaseHas('users', ['id' => 1]); });",
            'event' => "test('x', function () { \$component->assertDispatched('saved'); });",
            'forbidden' => "test('x', function () { \$component->assertForbidden(); });",
            'validation' => "test('x', function () { \$component->assertHasErrors(['name']); });",
            '4xx status' => "test('x', function () { \$component->assertStatus(403); });",
        ];

        foreach ($cases as $label => $source) {
            $this->assertTrue(\lc_block_has_effect($source), "{$label} was not classified as an outcome assertion");
        }
    }

    public function test_ok_status_and_see_are_smoke_not_behaviour(): void
    {
        foreach ([
            "test('x', function () { \$component->assertOk(); });",
            "test('x', function () { \$component->assertStatus(200); });",
            "test('x', function () { \$component->assertSee('سلام'); });",
            "test('x', function () { \$component->assertSet('open', true); });",
        ] as $source) {
            $this->assertFalse(\lc_block_has_effect($source), 'a surface assertion was classified as behaviour: '.$source);
        }
    }

    public function test_a_component_named_by_a_dataset_is_attributed_to_the_test(): void
    {
        $source = <<<'PHP'
<?php
dataset('lookups', [
    'one' => [['component' => 'kog.x']],
]);

test('delete is refused after revocation', function (array $lookup) {
    $instance = Livewire::test($lookup['component']);
    $instance->call('delete')->assertForbidden();
})->with('lookups');
PHP;

        $tokens = token_get_all($source);
        $blocks = \lc_test_blocks($tokens);
        $known = ['kog.x' => true];

        $this->assertCount(1, $blocks, 'the Pest test block was not recognised');

        $attributed = \lc_attributed_components(
            $blocks[0]['text'],
            $known,
            \lc_function_bodies($tokens),
            \lc_dataset_bodies($tokens),
            \lc_quoted_components($source, $known),
        );

        $this->assertSame(['kog.x' => true], $attributed, 'the dataset row did not attribute the component');
        $this->assertTrue(\lc_block_has_effect($blocks[0]['text']));
    }

    public function test_a_file_local_helper_that_mounts_the_component_is_followed(): void
    {
        $source = <<<'PHP'
<?php
function mountTab(): object
{
    return Livewire::test('units.index')->assertStatus(200);
}

test('save is refused', function () {
    $instance = mountTab();
    $instance->call('save')->assertForbidden();
});
PHP;

        $tokens = token_get_all($source);
        $blocks = \lc_test_blocks($tokens);
        $known = ['units.index' => true];

        $this->assertCount(1, $blocks);

        $attributed = \lc_attributed_components(
            $blocks[0]['text'],
            $known,
            \lc_function_bodies($tokens),
            \lc_dataset_bodies($tokens),
            \lc_quoted_components($source, $known),
        );

        $this->assertSame(['units.index' => true], $attributed, 'the helper mount was not followed');
    }

    public function test_heredoc_fixture_code_is_not_counted_as_a_component_mount(): void
    {
        // A fixture string in a test can contain a mount and an assertion.
        // That is data: counting it would attribute the analyzer's own
        // fixtures to real components and inflate BEHAV.
        $source = <<<'PHP'
<?php
test('fixture text is data', function () {
    $fixture = <<<'BLADE'
Livewire::test('units.index')->assertForbidden();
BLADE;
    expect($fixture)->toBeString();
});
PHP;

        $tokens = token_get_all($source);
        $blocks = \lc_test_blocks($tokens);
        $known = ['units.index' => true];

        $this->assertCount(1, $blocks);

        $attributed = \lc_attributed_components(
            $blocks[0]['text'],
            $known,
            \lc_function_bodies($tokens),
            \lc_dataset_bodies($tokens),
            \lc_quoted_components($source, $known),
        );

        $this->assertSame([], $attributed, 'a heredoc fixture was counted as a real component mount');
    }

    public function test_the_guard_fails_a_changed_component_with_no_behavioural_test(): void
    {
        // Self-contained fixture root: the assertion must not depend on which
        // real components in the tree happen to have no behavioural test yet.
        $root = sys_get_temp_dir().'/livewire-guard-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($root.'/resources/views/livewire');
        File::put(
            $root.'/resources/views/livewire/smoke.blade.php',
            "<?php\n\nnew class extends Component\n{\n    public function render(): mixed\n    {\n        return null;\n    }\n};\n?>",
        );

        try {
            exec(
                'php '.escapeshellarg(base_path('scripts/livewire-test-guard.php'))
                .' --root='.escapeshellarg($root)
                .' --files=resources/views/livewire/smoke.blade.php 2>&1',
                $output,
                $exit
            );

            $this->assertSame(1, $exit, "a smoke-only component must fail the ratchet:\n".implode("\n", $output));
            $this->assertStringContainsString('no behavioural test', implode("\n", $output));
            $this->assertStringContainsString('smoke', implode("\n", $output));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_the_guard_passes_a_changed_component_with_a_behavioural_test_and_ignores_partials(): void
    {
        exec(
            'php '.escapeshellarg(base_path('scripts/livewire-test-guard.php'))
            .' --files=resources/views/livewire/tickets/⚡inbox.blade.php,resources/views/livewire/hardware/table.blade.php 2>&1',
            $output,
            $exit
        );

        $this->assertSame(0, $exit, "a covered component and a partial must pass:\n".implode("\n", $output));
        $this->assertStringContainsString('tickets.inbox', implode("\n", $output));
        $this->assertStringNotContainsString('hardware.table', implode("\n", $output), 'a partial view must not be treated as a changed component');
    }
}
