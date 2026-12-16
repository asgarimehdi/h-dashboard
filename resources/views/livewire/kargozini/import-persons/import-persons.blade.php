<?php

use App\Imports\PersonImport;
use App\Jobs\ImportPersonsJob;
use App\Traits\ImportWizardFlow;
use Livewire\Component;
use Maatwebsite\Excel\Concerns\Import;

return new class extends Component
{
    use ImportWizardFlow;

    public function wizardConfig(): array
    {
        return [
            'title' => 'ورود اطلاعات پرسنل از فایل اکسل',
            'hintView' => 'livewire.partials.import-wizard-hint-persons',
            'cellsView' => 'livewire.partials.import-wizard-cells-persons',
            'showCompareKey' => false,
            'compareKey' => 'n_code',
            'permission' => 'manage_personnel',
            'importedEvent' => 'persons-imported',
            'refreshEvent' => 'refreshPersons',
            'columns' => [
                ['key' => 'n_code', 'label' => 'کد ملی'],
                ['key' => 'f_name', 'label' => 'نام'],
                ['key' => 'l_name', 'label' => 'نام خانوادگی'],
                ['key' => 't_id', 'label' => 'تحصیلات'],
                ['key' => 'e_id', 'label' => 'نوع استخدام'],
                ['key' => 's_id', 'label' => 'سمت'],
                ['key' => 'r_id', 'label' => 'ردیف'],
                ['key' => 'u_id', 'label' => 'واحد'],
            ],
        ];
    }

    protected function makeImport(): PersonImport&Import
    {
        return new PersonImport;
    }

    protected function dispatchImportJob(
        string $path,
        array $selectedActions,
        array $accessibleUnitIds,
        ?int $userId,
        string $statusToken,
        ?array $optimisticSnapshots = null,
    ): void {
        ImportPersonsJob::dispatch(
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
    <x-help:button section="persons-import" wireModel="showHelpModal" />
@endsection

@section('import-wizard-help-modal')
    <x-help:modal wireModel="showHelpModal" section="persons-import" />
@endsection

@include('livewire.partials.import-wizard')
