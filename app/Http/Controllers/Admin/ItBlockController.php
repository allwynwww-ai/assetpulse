<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\ItBlockRequest;
use App\Models\ItBlock;
use Illuminate\Database\Eloquent\Model;

class ItBlockController extends MasterController
{
    protected string $model = ItBlock::class;
    protected string $request = ItBlockRequest::class;
    protected string $routeName = 'admin.it-blocks';
    protected string $title = 'Income-tax Blocks';
    protected string $singular = 'IT Block';
    protected string $description = 'Blocks of assets and rates under the Income-tax Act (Appendix I). Map them on asset categories.';
    protected string $icon = 'layers';

    protected function query(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::query()->withCount('categories');
    }

    protected function columns(): array
    {
        return [
            ['label' => 'Code', 'value' => fn ($r) => '<span class="font-mono text-xs font-semibold text-slate-700">'.e($r->code).'</span>'],
            ['label' => 'Block', 'value' => fn ($r) => self::strong($r->name, $r->notes)],
            ['label' => 'Rate', 'class' => 'text-right', 'value' => fn ($r) => e(rtrim(rtrim(number_format((float) $r->rate, 2), '0'), '.')).'%'],
            ['label' => 'Additional dep.', 'value' => fn ($r) => $r->additional_eligible ? 'Eligible (20%)' : self::muted('—')],
            ['label' => 'Categories', 'class' => 'text-right', 'value' => fn ($r) => $r->categories_count],
        ];
    }

    protected function fields(Model $record): array
    {
        return [
            ['type' => 'section', 'label' => 'Block of assets'],
            ['name' => 'code', 'label' => 'Code', 'required' => true, 'placeholder' => 'PM15'],
            ['name' => 'name', 'label' => 'Name', 'required' => true, 'span' => 2, 'placeholder' => 'Plant & machinery (general)'],
            ['name' => 'rate', 'label' => 'Rate (WDV)', 'type' => 'number', 'step' => '0.01', 'min' => 0, 'max' => 100, 'suffix' => '%', 'required' => true],
            ['name' => 'additional_eligible', 'label' => 'Additional depreciation u/s 32(1)(iia)', 'type' => 'checkbox', 'value' => old('additional_eligible', $record->exists ? $record->additional_eligible : false), 'help' => 'New plant & machinery of a manufacturer: 20% (10% if used < 180 days, balance next year). Not for vehicles, office appliances or second-hand assets.', 'span' => 2],
            ['name' => 'notes', 'label' => 'Notes', 'span' => 'full', 'placeholder' => 'Appendix I, Part A, III(1)'],
        ];
    }
}
