<?php

namespace App\Http\Requests\Tenant;

class UpdateProfileRequest extends TenantRequest
{
    public function rules(): array
    {
        return [
            'hometown' => ['bail', 'present', 'nullable', 'string', 'max:150'],
        ];
    }

    public function attributes(): array
    {
        return ['hometown' => 'Quê quán'];
    }

    public function messages(): array
    {
        return ['present' => 'Hãy gửi trường quê quán.'] + parent::messages();
    }
}
