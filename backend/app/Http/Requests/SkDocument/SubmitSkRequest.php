<?php

namespace App\Http\Requests\SkDocument;

use App\Services\NormalizationService;
use Illuminate\Foundation\Http\FormRequest;

class SubmitSkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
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
            'nama' => 'required|string',
            'nuptk' => 'nullable|string',
            'nip' => 'nullable|string',
            'jenis_sk' => 'required|string',
            'jenis_pengajuan' => 'nullable|string|in:new,renew,bulk',
            'unit_kerja' => 'required|string',
            'jabatan' => 'nullable|string',
            'surat_permohonan_url' => 'required|string',
            'nomor_surat_permohonan' => 'nullable|string',
            'tanggal_surat_permohonan' => 'nullable|string',
            'tanggal_penetapan' => 'nullable|string',
            'status_kepegawaian' => 'nullable|string',
            'tempat_lahir' => 'nullable|string',
            'tanggal_lahir' => 'nullable|string',
            'pendidikan_terakhir' => 'nullable|string',
            'tmt' => 'nullable|string',
            'nomor_induk_maarif' => 'nullable|string|max:20',
            'alasan_pemberhentian' => 'nullable|string|in:pengunduran_diri,pensiun,meninggal_dunia,pelanggaran_disiplin,habis_kontrak,lainnya',
            'keterangan_pemberhentian' => 'nullable|string|max:1000',
            'tanggal_efektif_pemberhentian' => 'nullable|date',
            'teacher_id' => 'nullable|integer',
            'sk_lama_id' => 'nullable|integer',
            'nomor_sk_lama' => 'nullable|string',
            'gelar_baru' => 'nullable|string',
        ];
    }
}
