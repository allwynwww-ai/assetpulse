<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\TenantFormRequest;

class ItBlockRequest extends TenantFormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['code' => strtoupper(trim((string) $this->code))]);
        $this->booleans(['additional_eligible']);
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:20', $this->uniqueInCompany('it_blocks', 'code')],
            'name' => ['required', 'string', 'max:255'],
            'rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'additional_eligible' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
