<?php

namespace App\Http\Requests\Owner;

class StoreMaintenanceRequest extends OwnerRequest
{
    public function rules(): array
    {
        return [
            'room_id' => ['required', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:150'],
            'description' => ['required', 'string', 'max:8000'],
        ];
    }

    public function attributes(): array
    {
        return parent::attributes() + ['title' => 'Tiêu đề', 'description' => 'Nội dung sự cố'];
    }
}
