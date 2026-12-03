<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * #2000/#2055: the import wizards are thin adapters over one shared flow. This
 * test turns the "shared logic lives in one place" done-criterion into a
 * permanent guard, so the next wizard fix cannot be copied back into an
 * adapter.
 */
class ImportWizardDeduplicationTest extends TestCase
{
    /** @var list<string> */
    private const ADAPTERS = [
        'resources/views/livewire/hardware/import-hardware/import-hardware.blade.php',
        'resources/views/livewire/kargozini/import-persons/import-persons.blade.php',
        'resources/views/livewire/units/import-units/import-units.blade.php',
    ];

    /** @var list<string> */
    private const SHARED_METHODS = [
        'mount',
        'resetForm',
        'updatedFile',
        'importPreview',
        'confirmImport',
        'checkImportStatus',
        'cancelImport',
        'updatedCompareKey',
        'hasImportScope',
        'fileMatchesPreview',
        'importablePath',
        'uploadExtension',
        'tableHeaders',
        'rowDecorations',
        'previewRows',
        'previewPage',
        'previewStats',
        'previewErrors',
        'rowActionFor',
        'setRowAction',
        'applyBulkAction',
        'defaultActionFor',
        'rowCarriesActionKey',
        'getSelectedActions',
    ];

    public function test_import_wizard_adapters_do_not_redeclare_the_shared_flow(): void
    {
        foreach (self::ADAPTERS as $adapter) {
            $source = (string) file_get_contents(base_path($adapter));

            foreach (self::SHARED_METHODS as $method) {
                $this->assertStringNotContainsString(
                    'function '.$method.'(',
                    $source,
                    "[{$adapter}] redeclares the shared [{$method}] flow; it belongs in ImportWizardFlow."
                );
            }
        }
    }

    public function test_import_wizard_adapters_stay_thin(): void
    {
        $total = 0;

        foreach (self::ADAPTERS as $adapter) {
            $total += substr_count((string) file_get_contents(base_path($adapter)), "\n");
        }

        // #2055: the third adapter raised the budget from 150 to 240 (three
        // thin ~75-line files). The pin is on the TOTAL on purpose: a single
        // adapter growing means the shared flow is being copied back in.
        $this->assertLessThan(240, $total, 'the adapters grew — shared logic is being copied back into them');
    }

    public function test_shared_flow_owns_the_wizard_methods(): void
    {
        $trait = (string) file_get_contents(base_path('app/Traits/ImportWizardFlow.php'));

        foreach (self::SHARED_METHODS as $method) {
            $this->assertStringContainsString('function '.$method.'(', $trait);
        }
    }
}
