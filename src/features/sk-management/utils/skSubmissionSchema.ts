import * as z from "zod"

export type SkFormValues = {
  jenisSk: string
  jenisPengajuan: "new" | "renew"
  nama: string
  nuptk?: string
  nip?: string
  nomor_induk_maarif?: string
  jabatan: string
  unit_kerja: string
  keterangan?: string
  tempat_lahir: string
  tanggal_lahir: string
  pendidikan_terakhir: string
  tmt: string
  status_kepegawaian?: string
  nomor_surat_permohonan?: string
  tanggal_surat_permohonan?: string
  // SK Pemberhentian
  alasan_pemberhentian?: string
  keterangan_pemberhentian?: string
  tanggal_efektif_pemberhentian?: string
  // SK Perubahan Status
  teacher_id?: number
  sk_lama_id?: number
  nomor_sk_lama?: string
  gelar_baru?: string
}

export const ALASAN_PEMBERHENTIAN_OPTIONS = [
  { value: 'pengunduran_diri', label: 'Pengunduran Diri' },
  { value: 'pensiun', label: 'Pensiun' },
  { value: 'meninggal_dunia', label: 'Meninggal Dunia' },
  { value: 'pelanggaran_disiplin', label: 'Pelanggaran Disiplin' },
  { value: 'habis_kontrak', label: 'Habis Kontrak' },
  { value: 'lainnya', label: 'Lainnya' },
] as const

export function createSkSubmissionSchema(isSuperAdmin: boolean) {
  return z
    .object({
      jenisSk: z.string().min(1, "Jenis SK wajib dipilih"),
      jenisPengajuan: z.enum(["new", "renew"]),
      nama: z.string().min(3, "Nama wajib diisi minimal 3 karakter"),
      nuptk: z.string().optional(),
      nip: z.string().optional(),
      nomor_induk_maarif: z
        .string()
        .max(20, "NIM maksimal 20 karakter")
        .regex(/^\d*$/, "NIM hanya boleh berisi angka")
        .optional(),
      jabatan: z.string().min(1, "Jabatan wajib diisi"),
      unit_kerja: isSuperAdmin
        ? z.string().min(1, "Unit Kerja wajib diisi")
        : z.string().min(1, "Madrasah tidak valid. Pilih dari daftar yang tersedia."),
      keterangan: z.string().optional(),
      tempat_lahir: z.string().min(1, "Tempat Lahir wajib diisi"),
      tanggal_lahir: z.string().min(1, "Tanggal Lahir wajib diisi"),
      pendidikan_terakhir: z.string().min(1, "Pendidikan Terakhir wajib diisi"),
      tmt: z.string().min(1, "Tanggal Mulai Tugas wajib diisi"),
      status_kepegawaian: z.string().optional(),
      nomor_surat_permohonan: z.string().optional(),
      tanggal_surat_permohonan: z.string().optional(),
      alasan_pemberhentian: z.string().optional(),
      keterangan_pemberhentian: z.string().max(1000).optional(),
      tanggal_efektif_pemberhentian: z.string().optional(),
      teacher_id: z.number().optional(),
      sk_lama_id: z.number().optional(),
      nomor_sk_lama: z.string().optional(),
      gelar_baru: z.string().optional(),
    })
    .refine(
      (data) => data.jenisSk !== 'SK Pemberhentian' || !!data.alasan_pemberhentian,
      { message: 'Alasan pemberhentian wajib diisi', path: ['alasan_pemberhentian'] }
    )
    .refine(
      (data) => data.jenisSk !== 'SK Pemberhentian' || !!data.tanggal_efektif_pemberhentian,
      { message: 'Tanggal efektif pemberhentian wajib diisi', path: ['tanggal_efektif_pemberhentian'] }
    )
    .refine(
      (data) => data.alasan_pemberhentian !== 'lainnya' || !!data.keterangan_pemberhentian,
      { message: 'Keterangan wajib diisi jika alasan adalah "Lainnya"', path: ['keterangan_pemberhentian'] }
    )
    .refine(
      (data) => data.jenisSk !== 'SK Perubahan Status' || !!data.nomor_sk_lama,
      { message: 'Nomor SK Tendik lama yang dicabut wajib diisi', path: ['nomor_sk_lama'] }
    )
}
