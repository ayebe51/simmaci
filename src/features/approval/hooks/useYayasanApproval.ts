import { useEffect, useState } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { toast } from "sonner"
import { authApi, headmasterApi, mediaApi } from "@/lib/api"
import { fetchDocumentBlob } from "../utils/documentPreview"

export function useYayasanApproval() {
  const user = authApi.getStoredUser()
  const queryClient = useQueryClient()

  const { data: requestsRes, isLoading, refetch } = useQuery({
    queryKey: ['headmaster-approvals'],
    queryFn: () => headmasterApi.list({ per_page: 100 }),
    staleTime: 0,
  })

  const { data: nextNomorData } = useQuery({
    queryKey: ['headmaster-next-nomor'],
    queryFn: () => headmasterApi.getNextNomor(),
  })

  const requests = requestsRes?.data || []

  const [isUploadModalOpen, setIsUploadModalOpen] = useState(false)
  const [isRejectModalOpen, setIsRejectModalOpen] = useState(false)
  const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false)
  const [deleteTarget, setDeleteTarget] = useState<any>(null)
  const [selectedId, setSelectedId] = useState<number | null>(null)
  const [rejectReason, setRejectReason] = useState("")
  const [isProcessing, setIsProcessing] = useState(false)

  const [isDocViewerOpen, setIsDocViewerOpen] = useState(false)
  const [selectedCandidate, setSelectedCandidate] = useState<any>(null)
  const [activeDocTab, setActiveDocTab] = useState<"surat_permohonan" | "ijazah" | "metadata">("surat_permohonan")
  const [docBlobUrl, setDocBlobUrl] = useState<string | null>(null)
  const [docHtml, setDocHtml] = useState<string | null>(null)
  const [docLoading, setDocLoading] = useState(false)
  const [docError, setDocError] = useState<string | null>(null)
  const [docFileType, setDocFileType] = useState<"pdf" | "docx" | "image" | "other" | null>(null)
  const [currentDocUrl, setCurrentDocUrl] = useState<string | null>(null)

  const [nomorFormat, setNomorFormat] = useState(() =>
    localStorage.getItem('kamad_nomor_format') || "{NOMOR}/PC.L/A.II/H-34.B/{BULAN}/{TAHUN}"
  )
  const [nomorStart, setNomorStart] = useState(() =>
    localStorage.getItem('kamad_nomor_start') || "0001"
  )
  const [tanggalPenetapan, setTanggalPenetapan] = useState(() =>
    localStorage.getItem('kamad_tanggal_penetapan') || ""
  )
  const [jenisKepala, setJenisKepala] = useState<"auto" | "nonpns" | "pns" | "plt">(() =>
    (localStorage.getItem('kamad_jenis_kepala') as "auto" | "nonpns" | "pns" | "plt") || "auto"
  )
  const [tahunAjaran, setTahunAjaran] = useState(() => {
    const saved = localStorage.getItem('kamad_tahun_ajaran')
    if (saved) return saved
    const now = new Date()
    const y = now.getFullYear()
    const m = now.getMonth() + 1
    return m >= 7 ? `${y}/${y + 1}` : `${y - 1}/${y}`
  })

  const updateNomorFormat = (v: string) => { setNomorFormat(v); localStorage.setItem('kamad_nomor_format', v) }
  const updateNomorStart = (v: string) => { setNomorStart(v); localStorage.setItem('kamad_nomor_start', v) }
  const updateTanggal = (v: string) => { setTanggalPenetapan(v); localStorage.setItem('kamad_tanggal_penetapan', v) }
  const updateJenisKepala = (v: string) => {
    const typed = v as "auto" | "nonpns" | "pns" | "plt"
    setJenisKepala(typed)
    localStorage.setItem('kamad_jenis_kepala', typed)
  }
  const updateTahunAjaran = (v: string) => { setTahunAjaran(v); localStorage.setItem('kamad_tahun_ajaran', v) }

  useEffect(() => {
    if (nextNomorData?.next_seq_formatted) {
      const dbNext = nextNomorData.next_seq_formatted
      const savedLocal = localStorage.getItem('kamad_nomor_start')
      const localNum = parseInt(savedLocal || "0", 10)
      const dbNum = nextNomorData.next_seq

      if (dbNum > localNum || !savedLocal || localNum <= 1) {
        setNomorStart(dbNext)
        localStorage.setItem('kamad_nomor_start', dbNext)
      }
    }
  }, [nextNomorData])

  const handleDeleteTenure = async () => {
    if (!deleteTarget || isProcessing) return
    setIsProcessing(true)
    try {
      await headmasterApi.delete(deleteTarget.id)
      setIsDeleteModalOpen(false)
      setDeleteTarget(null)
      await queryClient.invalidateQueries({ queryKey: ['headmaster-approvals'] })
      await refetch()
      toast.success(`Pengajuan ${deleteTarget.teacher?.nama || deleteTarget.teacher_name} berhasil dihapus.`)
    } catch (e: unknown) {
      const err = e as { response?: { data?: { message?: string } }; message?: string }
      toast.error("Gagal hapus: " + (err.response?.data?.message || err.message))
    } finally {
      setIsProcessing(false)
    }
  }

  const handleApprove = async (id: number) => {
    setIsProcessing(true)
    try {
      await headmasterApi.approve(id, {
        nomor_sk: nomorStart,
        tanggal_penetapan: tanggalPenetapan || new Date().toISOString().split('T')[0],
      })
      toast.success("SK Kepala Disetujui!")
      queryClient.invalidateQueries({ queryKey: ['schools'] })
      queryClient.invalidateQueries({ queryKey: ['headmaster-next-nomor'] })
      refetch()
    } catch (e: unknown) {
      const err = e as { response?: { data?: { message?: string } } }
      toast.error("Gagal: " + (err.response?.data?.message || "Unknown error"))
    } finally {
      setIsProcessing(false)
    }
  }

  const handleReject = async () => {
    if (!selectedId || !rejectReason.trim()) return
    setIsProcessing(true)
    try {
      await headmasterApi.reject(selectedId, { rejection_reason: rejectReason })
      toast.success("SK Kepala Ditolak")
      setIsRejectModalOpen(false)
      refetch()
    } catch (e: unknown) {
      const err = e as { response?: { data?: { message?: string } } }
      toast.error("Gagal: " + (err.response?.data?.message || "Unknown error"))
    } finally {
      setIsProcessing(false)
    }
  }

  const handleUploadSkFinal = async (file: File) => {
    if (!selectedId) return
    setIsProcessing(true)
    try {
      const formData = new FormData()
      formData.append('file', file)
      formData.append('folder', 'sk-final')
      const media = await mediaApi.upload(formData)
      await headmasterApi.update(selectedId, { sk_url: media.url })
      toast.success("SK Final Berhasil Diunggah")
      setIsUploadModalOpen(false)
      refetch()
    } catch {
      toast.error("Gagal Upload")
    } finally {
      setIsProcessing(false)
    }
  }

  const loadCandidateDocument = async (candidate: any, tab: "surat_permohonan" | "ijazah" | "metadata") => {
    if (docBlobUrl) {
      URL.revokeObjectURL(docBlobUrl)
      setDocBlobUrl(null)
    }
    setDocHtml(null)
    setDocError(null)
    setDocFileType(null)
    setCurrentDocUrl(null)

    if (tab === "metadata") {
      setDocLoading(false)
      return
    }

    const targetUrl =
      tab === "surat_permohonan"
        ? candidate?.surat_permohonan_url || candidate?.sk_url || candidate?.teacher?.surat_permohonan_url
        : candidate?.teacher?.ijazah_url

    if (!targetUrl) {
      setDocLoading(false)
      setDocError(
        tab === "surat_permohonan"
          ? "Surat Permohonan belum diunggah oleh madrasah pengaju."
          : "Berkas Ijazah belum tersedia pada profil guru."
      )
      return
    }

    setCurrentDocUrl(targetUrl)
    setDocLoading(true)

    try {
      const { blob, mimeType } = await fetchDocumentBlob(targetUrl)
      const urlExt = targetUrl.split('?')[0].split('#')[0].split('.').pop()?.toLowerCase() || ''
      const isPdf = mimeType.includes('pdf') || urlExt === 'pdf'
      const isDocx = mimeType.includes('word') || mimeType.includes('officedocument') || urlExt === 'docx' || urlExt === 'doc'
      const isImg = mimeType.startsWith('image/') || ['png', 'jpg', 'jpeg', 'webp'].includes(urlExt)

      const blobUrl = URL.createObjectURL(blob)
      setDocBlobUrl(blobUrl)

      if (isDocx) {
        setDocFileType('docx')
        try {
          const mammoth = await import('mammoth')
          const arrayBuffer = await blob.arrayBuffer()
          const result = await mammoth.default.convertToHtml({ arrayBuffer })
          setDocHtml(result.value)
        } catch (docxErr) {
          console.warn("Gagal parse docx", docxErr)
        }
      } else if (isPdf) {
        setDocFileType('pdf')
      } else if (isImg) {
        setDocFileType('image')
      } else {
        setDocFileType('other')
      }
    } catch (e: unknown) {
      const err = e as { message?: string }
      setDocError(err?.message || "Gagal memuat dokumen.")
    } finally {
      setDocLoading(false)
    }
  }

  return {
    user,
    queryClient,
    requests,
    isLoading,
    refetch,
    nextNomorData,
    isUploadModalOpen,
    setIsUploadModalOpen,
    isRejectModalOpen,
    setIsRejectModalOpen,
    isDeleteModalOpen,
    setIsDeleteModalOpen,
    deleteTarget,
    setDeleteTarget,
    selectedId,
    setSelectedId,
    rejectReason,
    setRejectReason,
    isProcessing,
    setIsProcessing,
    isDocViewerOpen,
    setIsDocViewerOpen,
    selectedCandidate,
    setSelectedCandidate,
    activeDocTab,
    setActiveDocTab,
    docBlobUrl,
    setDocBlobUrl,
    docHtml,
    setDocHtml,
    docLoading,
    docError,
    setDocError,
    docFileType,
    currentDocUrl,
    nomorFormat,
    nomorStart,
    tanggalPenetapan,
    jenisKepala,
    tahunAjaran,
    updateNomorFormat,
    updateNomorStart,
    updateTanggal,
    updateJenisKepala,
    updateTahunAjaran,
    handleDeleteTenure,
    handleApprove,
    handleReject,
    handleUploadSkFinal,
    loadCandidateDocument,
  }
}
