<?php

namespace App\Http\Requests\SkDocument;

use Illuminate\Foundation\Http\FormRequest;

class BatchUpdateStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return in_array($this->user()?->role, ['super_admin', 'admin_yayasan'], true);
    }

    public function rules(): array
    {
        return [
            'ids' => 'required|array|max:50',
            'ids.*' => 'integer',
            'status' => 'required|string|in:approved,rejected',
            'rejection_reason' => 'nullable|string',
        ];
    }
}
