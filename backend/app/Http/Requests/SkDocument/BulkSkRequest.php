<?php

namespace App\Http\Requests\SkDocument;

use Illuminate\Foundation\Http\FormRequest;

class BulkSkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'documents' => 'required|array',
            'surat_permohonan_url' => 'required|string',
            'nomor_permohonan' => 'nullable|string|max:255',
            'tanggal_permohonan' => 'nullable|date_format:Y-m-d',
            'documents.*.tanggal_permohonan' => 'nullable|date_format:Y-m-d',
        ];
    }

    public function messages(): array
    {
        return [
            'tanggal_permohonan.date_format' => 'Format Tanggal Surat Permohonan pada formulir tidak valid. Gunakan pemilih tanggal (format YYYY-MM-DD).',
            'documents.*.tanggal_permohonan.date_format' => 'Format Tanggal Surat Permohonan pada formulir tidak valid. Gunakan pemilih tanggal (format YYYY-MM-DD).',
        ];
    }
}
