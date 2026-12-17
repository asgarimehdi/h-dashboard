<?php

use App\Imports\HardwareImport;
use App\Jobs\ImportHardwareJob;
use App\Traits\ImportWizardFlow;
use Livewire\Component;
use Maatwebsite\Excel\Concerns\Import;

return new class extends Component
{
    use ImportWizardFlow;

    public function wizardConfig(): array
    {
        return [
            'title' => 'ورود اطلاعات شناسنامه سخت‌افزار از فایل اکسل',
            'hintView' => 'livewire.partials.import-wizard-hint-hardware',
            'cellsView' => 'livewire.partials.import-wizard-cells-hardware',
            'showCompareKey' => true,
            'compareKey' => 'pc_name',
            'permission' => 'manage_hardware',
            'importedEvent' => 'hardware-imported',
            'refreshEvent' => 'refreshHardware',
            'columns' => [
                ['key' => 'pc_name', 'label' => 'نام دستگاه'],
                ['key' => 'n_code', 'label' => 'کد پرسنلی'],
                ['key' => 'type', 'label' => 'نوع'],
                ['key' => 'cpu', 'label' => 'CPU'],
                ['key' => 'ram', 'label' => 'RAM'],
                ['key' => 'hdd', 'label' => 'HDD'],
                ['key' => 'mac', 'label' => 'MAC'],
            ],
        ];
    }

    protected function makeImport(): HardwareImport&Import
    {
        $import = new HardwareImport;
        $import->setCompareKey($this->compareKey);

        return $import;
    }

    protected function dispatchImportJob(
        string $path,
        array $selectedActions,
        array $accessibleUnitIds,
        ?int $userId,
        string $statusToken,
        ?array $optimisticSnapshots = null,
    ): void {
        ImportHardwareJob::dispatch(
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
    <x-help:button section="hardware-import" wireModel="showHelpModal" />
@endsection

@section('import-wizard-help-modal')
    <x-help:modal wireModel="showHelpModal" section="hardware-import" />
@endsection

@include('livewire.partials.import-wizard')
