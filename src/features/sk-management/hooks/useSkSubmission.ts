import { useEffect, useMemo, useRef, useState } from "react"
import { useNavigate } from "react-router-dom"
import { useForm } from "react-hook-form"
import { zodResolver } from "@hookform/resolvers/zod"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import { toast } from "sonner"
import { authApi, mediaApi, schoolApi, skApi, skTemplateApi, teacherApi } from "@/lib/api"
import { DASHBOARD_QUERY_KEYS } from "@/features/dashboard/utils/queryKeys"
import { createSkSubmissionSchema, SkFormValues } from "../utils/skSubmissionSchema"

export function useSkSubmission() {
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const [isSubmitting, setIsSubmitting] = useState(false)
  const [isUploading, setIsUploading] = useState(false)
  const [activeTab, setActiveTab] = useState("single")
  const fileInputRef = useRef<HTMLInputElement>(null)
  const [selectedFile, setSelectedFile] = useState<File | null>(null)
  const [minPemberhentianDate] = useState(() =>
    new Date(Date.now() - 365 * 24 * 60 * 60 * 1000).toISOString().split('T')[0]
  )

  const user = authApi.getStoredUser()
  const isOperator = user?.role === "operator"
  const isSuperAdmin = ["super_admin", "admin_yayasan"].includes(user?.role)

  const { data: suratPermohonanTemplate, isLoading: isLoadingTemplate, error: templateError } = useQuery({
    queryKey: ['sk-template-surat-permohonan'],
    queryFn: () => skTemplateApi.getActiveSuratPermohonan(),
    retry: false,
  })

  const handleDownloadTemplate = async () => {
    if (!suratPermohonanTemplate?.id) {
      toast.error("Template surat permohonan belum tersedia. Hubungi administrator untuk mengaktifkan template.")
      return
    }

    try {
      const response = await skTemplateApi.downloadUrl(suratPermohonanTemplate.id)
      let filename = `template-surat-permohonan.docx`
      const contentDisposition = response.headers?.['content-disposition']
      if (contentDisposition) {
        const match = contentDisposition.match(/filename="?([^"]+)"?/)
        if (match) filename = match[1]
      }

      const blob = response.data instanceof Blob ? response.data : new Blob([response.data])
      const downloadUrl = window.URL.createObjectURL(blob)
      const link = document.createElement('a')
      link.href = downloadUrl
      link.download = filename
      document.body.appendChild(link)
      link.click()
      document.body.removeChild(link)
      window.URL.revokeObjectURL(downloadUrl)

      toast.success("Template berhasil diunduh")
    } catch (error) {
      console.error('Download template error:', error)
      toast.error(error instanceof Error ? error.message : 'Gagal mengunduh template')
    }
  }

  const skSchema = useMemo(() => createSkSubmissionSchema(isSuperAdmin), [isSuperAdmin])

  const form = useForm<SkFormValues>({
    resolver: zodResolver(skSchema),
    defaultValues: {
      jenisPengajuan: "new",
      unit_kerja: isOperator ? (user?.unit || "") : "",
    },
    mode: "onChange",
  })

  const watchedJenisSk = form.watch("jenisSk")
  const watchedAlasan = form.watch("alasan_pemberhentian")
  const watchedTmt = form.watch("tmt")
  const isPemberhentian = watchedJenisSk === 'SK Pemberhentian'
  const isPerubahanStatus = watchedJenisSk === 'SK Perubahan Status'

  const { data: tendikData } = useQuery({
    queryKey: ['tendik-options', user?.school_id],
    queryFn: () => teacherApi.list({ status: 'Tendik', per_page: 200 }),
    enabled: isPerubahanStatus,
  })

  type TendikOption = {
    id: number
    nama: string
    tempat_lahir?: string
    tanggal_lahir?: string
    tmt?: string
    nuptk?: string
    nip?: string
    nomor_induk_maarif?: string
  }

  const tendikList: TendikOption[] = Array.isArray(tendikData)
    ? tendikData
    : tendikData?.data || []

  const handleSelectTendik = async (teacherIdStr: string) => {
    const tId = parseInt(teacherIdStr, 10)
    const t = tendikList.find((item) => item.id === tId)
    if (!t) return

    form.setValue("teacher_id", t.id)
    form.setValue("nama", t.nama, { shouldValidate: true })
    form.setValue("tempat_lahir", t.tempat_lahir || "", { shouldValidate: true })
    form.setValue("tanggal_lahir", t.tanggal_lahir ? t.tanggal_lahir.split("T")[0] : "", { shouldValidate: true })
    form.setValue("tmt", t.tmt ? t.tmt.split("T")[0] : "", { shouldValidate: true })
    form.setValue("nuptk", t.nuptk || "")
    form.setValue("nip", t.nip || "")
    form.setValue("nomor_induk_maarif", t.nomor_induk_maarif || "")
    form.setValue("pendidikan_terakhir", "S1", { shouldValidate: true })
    form.setValue("jabatan", "Guru Mapel", { shouldValidate: true })

    try {
      const skRes = await skApi.list({ search: t.nama, per_page: 5 })
      const docs = Array.isArray(skRes) ? skRes : skRes?.data || []
      const activeOldSk = docs.find(
        (doc: { id: number; nomor_sk: string; teacher_id?: number; nama?: string; status?: string }) =>
          (doc.teacher_id === t.id || doc.nama?.toLowerCase().includes(t.nama.toLowerCase())) &&
          ['approved', 'active'].includes((doc.status || '').toLowerCase())
      )
      if (activeOldSk) {
        form.setValue("sk_lama_id", activeOldSk.id)
        form.setValue("nomor_sk_lama", activeOldSk.nomor_sk, { shouldValidate: true })
      }
    } catch (e) {
      console.warn("Gagal fetch SK lama:", e)
    }
  }

  const calculatedStatus = useMemo(() => {
    if (!watchedTmt) return null
    const tmtDate = new Date(watchedTmt)
    if (isNaN(tmtDate.getTime())) return null
    const diffYears = (new Date().getTime() - tmtDate.getTime()) / (1000 * 60 * 60 * 24 * 365.25)
    return diffYears >= 2 ? "GTY" : "GTT"
  }, [watchedTmt])

  const { data: schoolProfile } = useQuery({
    queryKey: ['school-profile-me'],
    queryFn: () => schoolApi.profile(),
    enabled: isOperator,
  })

  useEffect(() => {
    if (schoolProfile?.nama && !form.getValues('unit_kerja')) {
      form.setValue('unit_kerja', schoolProfile.nama)
    }
  }, [schoolProfile, form])

  const isSkLocked = (() => {
    if (!isOperator) return false
    if (!schoolProfile) return false
    const jenjang = (schoolProfile.jenjang || "").toUpperCase()
    const isRaTk = jenjang === "RA" || jenjang === "TK" || jenjang.includes("RA") || jenjang.includes("TK")
    if (isRaTk) return false
    if (schoolProfile.sk_submission_unlocked === true) return false
    return true
  })()

  const createRequestMutation = useMutation({
    mutationFn: (data: Record<string, unknown>) => skApi.submitRequest(data),
    onSuccess: () => {
      toast.success("✅ Pengajuan SK berhasil dikirim! Menunggu verifikasi admin.")
      queryClient.invalidateQueries({ queryKey: ['sk-documents'] })
      queryClient.invalidateQueries({ queryKey: DASHBOARD_QUERY_KEYS.stats })
      queryClient.invalidateQueries({ queryKey: DASHBOARD_QUERY_KEYS.schoolStats })
      queryClient.invalidateQueries({ queryKey: DASHBOARD_QUERY_KEYS.charts })
      navigate("/dashboard/sk")
    },
    onError: (err: { response?: { data?: { message?: string } }; message?: string }) =>
      toast.error("Gagal mengirim pengajuan: " + (err.response?.data?.message || err.message)),
  })

  const handleFileChange = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0]
    if (file) {
      if (file.type !== "application/pdf" && !file.name.toLowerCase().endsWith(".pdf")) {
        e.target.value = ""
        return toast.error("Format tidak didukung. Surat permohonan harus berupa file PDF.")
      }
      if (file.size > 5 * 1024 * 1024) {
        e.target.value = ""
        return toast.error("Ukuran file maksimal 5MB.")
      }
      setSelectedFile(file)
      toast.success(`File terpilih: ${file.name}`)
    }
  }

  const onSubmit = async (data: SkFormValues) => {
    const unitKerja = data.unit_kerja || schoolProfile?.nama || user?.unit || ""

    if (!selectedFile) {
      toast.error("Wajib mengunggah Surat Permohonan resmi.")
      return
    }
    setIsSubmitting(true)
    try {
      setIsUploading(true)
      let fileUrl: string
      try {
        const uploadRes = await mediaApi.upload(selectedFile, 'sk-requests')
        fileUrl = uploadRes.url
        if (!fileUrl) throw new Error('URL file tidak diterima dari server')
      } catch (uploadErr: unknown) {
        const err = uploadErr as { response?: { data?: { message?: string } }; message?: string }
        toast.error("Gagal upload dokumen: " + (err.response?.data?.message || err.message))
        return
      } finally {
        setIsUploading(false)
      }

      await createRequestMutation.mutateAsync({
        nama: data.nama,
        nuptk: data.nuptk || undefined,
        nip: data.nip || undefined,
        nomor_induk_maarif: data.nomor_induk_maarif || undefined,
        jenis_sk: data.jenisSk,
        jenis_pengajuan: data.jenisPengajuan,
        unit_kerja: unitKerja,
        jabatan: data.jabatan,
        tmt: data.tmt || undefined,
        tempat_lahir: data.tempat_lahir || undefined,
        tanggal_lahir: data.tanggal_lahir || undefined,
        pendidikan_terakhir: data.pendidikan_terakhir || undefined,
        surat_permohonan_url: fileUrl,
        nomor_surat_permohonan: data.nomor_surat_permohonan || undefined,
        tanggal_surat_permohonan: data.tanggal_surat_permohonan || undefined,
        status_kepegawaian: data.status_kepegawaian || (data.jenisSk?.includes("GTY") ? "GTY" : "GTT"),
        ...(data.jenisSk === 'SK Pemberhentian' && {
          alasan_pemberhentian: data.alasan_pemberhentian,
          keterangan_pemberhentian: data.keterangan_pemberhentian || undefined,
          tanggal_efektif_pemberhentian: data.tanggal_efektif_pemberhentian,
        }),
        ...(data.jenisSk === 'SK Perubahan Status' && {
          teacher_id: data.teacher_id,
          sk_lama_id: data.sk_lama_id,
          nomor_sk_lama: data.nomor_sk_lama,
          gelar_baru: data.gelar_baru,
        }),
      })
    } catch (err: unknown) {
      const errorObj = err as { response?: { data?: { message?: string } }; message?: string }
      toast.error("Gagal menyimpan pengajuan: " + (errorObj.response?.data?.message || errorObj.message || "Terjadi kesalahan"))
    } finally {
      setIsSubmitting(false)
      setIsUploading(false)
    }
  }

  return {
    navigate,
    form,
    user,
    isOperator,
    isSuperAdmin,
    activeTab,
    setActiveTab,
    isSubmitting,
    isUploading,
    fileInputRef,
    selectedFile,
    suratPermohonanTemplate,
    isLoadingTemplate,
    templateError,
    handleDownloadTemplate,
    watchedJenisSk,
    watchedAlasan,
    isPemberhentian,
    isPerubahanStatus,
    tendikList,
    handleSelectTendik,
    calculatedStatus,
    schoolProfile,
    isSkLocked,
    handleFileChange,
    onSubmit,
    minPemberhentianDate,
  }
}
