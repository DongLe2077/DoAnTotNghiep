<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\Concerns\InvoiceFilterRules;

class InvoiceIndexRequest extends OwnerRequest
{
    use InvoiceFilterRules { rules as private invoiceRules; }

    public function rules(): array
    {
        return $this->invoiceRules() + [
            'q' => ['sometimes', 'string', 'max:100'],
            'collectible' => ['sometimes', 'boolean'],
        ];
    }
}
