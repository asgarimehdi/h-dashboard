<?php

use App\Imports\UnitsImport;
use App\Jobs\ImportUnitsJob;
use App\Traits\ImportWizardFlow;
use Livewire\Component;
use Maatwebsite\Excel\Concerns\Import;

return new class extends Component
{
    use ImportWizardFlow;

    public function wizardConfig(): array
    {
        return [
            'title' => 'ورود اطلاعات واحدهای سازمانی از فایل اکسل',
            'hintView' => 'livewire.partials.import-wizard-hint-units',
            'cellsView' => 'livewire.partials.import-wizard-cells-units',
            'showCompareKey' => false,
            'compareKey' => 'full_path',
            'permission' => 'import-units',
            'importedEvent' => 'units-imported',
            'refreshEvent' => 'refreshUnits',
            'columns' => [
                ['key' => 'full_path', 'label' => 'مسیر کامل'],
                ['key' => 'unit_type', 'label' => 'نوع واحد'],
                ['key' => 'province', 'label' => 'استان'],
                ['key' => 'county', 'label' => 'شهرستان'],
                ['key' => 'status', 'label' => 'وضعیت'],
            ],
        ];
    }

    protected function makeImport(): UnitsImport&Import
    {
        return new UnitsImport;
    }

    protected function dispatchImportJob(
        string $path,
        array $selectedActions,
        array $accessibleUnitIds,
        ?int $userId,
        string $statusToken,
        ?array $optimisticSnapshots = null,
    ): void {
        ImportUnitsJob::dispatch(
            path: $path,
            compareKey: $this->compareKey,
            selectedActions: $selectedActions,
            accessibleUnitIds: $accessibleUnitIds,
            userId: $userId,
            source: 'import',
            ip: request()->ip(),
            userAgent: request()->userAgent(),
            statusToken: $statusToken,
            optimisticSnapshots: $optimisticSnapshots,
        );
    }
};
?>

@section('import-wizard-help-button')
    <x-help:button section="units-import" wireModel="showHelpModal" />
@endsection

@section('import-wizard-help-modal')
    <x-help:modal wireModel="showHelpModal" section="units-import" />
@endsection

@include('livewire.partials.import-wizard')
