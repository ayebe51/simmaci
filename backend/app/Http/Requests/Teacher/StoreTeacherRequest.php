<?php

namespace App\Http\Requests\Teacher;

use App\Rules\UniqueForTenant;
use App\Services\NormalizationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTeacherRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $normalizer = app(NormalizationService::class);

        $merged = [];
        if ($this->exists('nuptk')) {
            $merged['nuptk'] = $normalizer->normalizeNuptk($this->input('nuptk'));
        }
        if ($this->exists('nomor_induk_maarif')) {
            $merged['nomor_induk_maarif'] = $normalizer->normalizeNim($this->input('nomor_induk_maarif'));
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    public function rules(): array
    {
        return [
            'nama'                 => 'required|string|max:255',
            'nuptk'                => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('teachers', 'nuptk')->whereNull('deleted_at'),
            ],
            'nomor_induk_maarif'   => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('teachers', 'nomor_induk_maarif')->whereNull('deleted_at'),
            ],
            'nip'                  => 'nullable|string',
            'jenis_kelamin'        => 'nullable|in:L,P',
            'tempat_lahir'         => 'nullable|string|max:100',
            'tanggal_lahir'        => 'nullable|date',
            'pendidikan_terakhir'  => 'nullable|string',
            'mapel'                => 'nullable|string',
            'unit_kerja'           => 'nullable|string',
            'status'               => 'nullable|string',
            'phone_number'         => 'nullable|string|max:20',
            'email'                => 'nullable|email',
            'tmt'                  => 'nullable|date',
            'is_certified'         => 'nullable|boolean',
            'is_active'            => 'nullable|boolean',
            'pdpkpnu'              => 'nullable|string',
            'kecamatan'            => 'nullable|string',
            'kelurahan'            => 'nullable|string',
            'photo_id'             => 'nullable|string',
        ];
    }
}
