import { useState } from "react"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import { toast } from "sonner"
import { schoolApi, teacherApi } from "@/lib/api"
import { useDebounce } from "@/hooks/useDebounce"

export interface Teacher {
  id: number
  nuptk?: string
  nip?: string
  nomor_induk_maarif?: string
  nama: string
  status?: string
  mapel?: string
  unit_kerja?: string
  phone_number?: string
  is_certified?: boolean
  is_active: boolean
  pdpkpnu?: string
  provinsi?: string
  kabupaten?: string
  kecamatan?: string
  kelurahan?: string
  tempat_lahir?: string
  tanggal_lahir?: string
  tmt?: string
  pendidikan_terakhir?: string
  photoId?: string
  school_id?: number
  jenis_kelamin?: string
  email?: string
}

export const UNIQUE_KECAMATAN = [
  "Adipala", "Dayeuhluhur", "Kedungreja", "Nusawungu",
  "Bantarsari", "Gandrungmangu", "Kesugihan", "Patimuan",
  "Binangun", "Jeruklegi", "Kroya", "Pelumutan",
  "Cilacap Selatan", "Kampung Laut", "Majenang", "Sampang",
  "Cilacap Tengah", "Karangpucung", "Maos", "Sidareja",
  "Cilacap Utara", "Kawunganten", "Wanareja",
] as const

export function useTeacherList() {
  const queryClient = useQueryClient()
  const [searchTerm, setSearchTerm] = useState("")
  const debouncedSearchTerm = useDebounce(searchTerm, 500)
  const [filterKecamatan, setFilterKecamatan] = useState("all")
  const [filterSchool, setFilterSchool] = useState("all")
  const [filterStatus, setFilterStatus] = useState("all")
  const [activeFilter, setActiveFilter] = useState("active")
  const [currentPage, setCurrentPage] = useState(1)
  const itemsPerPage = 20

  const [user] = useState<any>(() => {
    const u = localStorage.getItem("user_data")
    try {
      return u ? JSON.parse(u) : null
    } catch {
      return null
    }
  })
  const isOperator = user?.role === "operator"
  const isSuperAdmin = user?.role === "super_admin" || user?.role === "admin_yayasan"
  const canEdit = true

  const { data: schoolsData } = useQuery({
    queryKey: ["schools-autocomplete"],
    queryFn: () => schoolApi.list(),
    enabled: isSuperAdmin,
  })

  const { data: teachersData, isLoading } = useQuery({
    queryKey: ["teachers", currentPage, debouncedSearchTerm, filterKecamatan, filterSchool, filterStatus, activeFilter],
    queryFn: () =>
      teacherApi.list({
        page: currentPage,
        per_page: itemsPerPage,
        search: debouncedSearchTerm || undefined,
        kecamatan: filterKecamatan === "all" ? undefined : filterKecamatan,
        school_id: filterSchool === "all" ? undefined : filterSchool,
        status: filterStatus === "all" ? undefined : filterStatus,
        is_active: activeFilter === "all" ? undefined : activeFilter === "active" ? 1 : 0,
      }),
  })

  const teachers = teachersData?.data || []
  const totalPages = teachersData?.last_page || 1

  const deleteMutation = useMutation({
    mutationFn: (id: number) => teacherApi.delete(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["teachers"] })
      toast.success("Guru berhasil dihapus")
    },
  })

  const updateMutation = useMutation({
    mutationFn: ({ id, data }: { id: number; data: Record<string, unknown> }) => teacherApi.update(id, data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["teachers"] })
      toast.success("Data guru berhasil diperbarui")
    },
  })

  const [selectedTeacherIds, setSelectedTeacherIds] = useState<Set<number>>(new Set())
  const toggleSelection = (id: number) => {
    const newSet = new Set(selectedTeacherIds)
    if (newSet.has(id)) newSet.delete(id)
    else newSet.add(id)
    setSelectedTeacherIds(newSet)
  }

  const [isAddOpen, setIsAddOpen] = useState(false)
  const [isEditMode, setIsEditMode] = useState(false)
  const [formData, setFormData] = useState<Partial<Teacher>>({})
  const [isImportModalOpen, setIsImportModalOpen] = useState(false)
  const [isDeleteAllOpen, setIsDeleteAllOpen] = useState(false)
  const [isExporting, setIsExporting] = useState(false)
  const [isDeduplicateOpen, setIsDeduplicateOpen] = useState(false)
  const [dryRunResult, setDryRunResult] = useState<any>(null)
  const [manualSelections, setManualSelections] = useState<any[]>([])
  const [confirmDelete, setConfirmDelete] = useState<Teacher | null>(null)

  const [previews, setPreviews] = useState<any[]>([])
  const [isPreviewModalOpen, setIsPreviewModalOpen] = useState(false)
  const [isCommitting, setIsCommitting] = useState(false)

  const [isGenerateOpen, setIsGenerateOpen] = useState(false)
  const [isGenerating, setIsGenerating] = useState(false)
  const [generateResult, setGenerateResult] = useState<any[]>([])

  const [isGenerateNimOpen, setIsGenerateNimOpen] = useState(false)
  const [isGeneratingNim, setIsGeneratingNim] = useState(false)
  const [generateNimResult, setGenerateNimResult] = useState<any[]>([])
  const [nimPreviewList, setNimPreviewList] = useState<any[]>([])
  const [isLoadingNimPreview, setIsLoadingNimPreview] = useState(false)

  const handleGenerateAccounts = async () => {
    setIsGenerating(true)
    try {
      const teacherIds = selectedTeacherIds.size > 0 ? Array.from(selectedTeacherIds) : undefined
      const res = await teacherApi.generateAccounts(teacherIds)
      setGenerateResult(res.accounts || [])
      toast.success(`Berhasil generate ${res.accounts?.length || 0} akun guru.`)
      queryClient.invalidateQueries({ queryKey: ["teachers"] })
    } catch (err: any) {
      toast.error("Gagal generate akun: " + (err.response?.data?.message || err.message))
    } finally {
      setIsGenerating(false)
    }
  }

  const handleOpenGenerateNim = async () => {
    setGenerateNimResult([])
    setNimPreviewList([])
    setIsGenerateNimOpen(true)
    setIsLoadingNimPreview(true)
    try {
      const res = await teacherApi.previewBulkNim(
        selectedTeacherIds.size > 0 ? Array.from(selectedTeacherIds) : undefined
      )
      setNimPreviewList(res.teachers || [])
    } catch {
      // fallback: tetap bisa generate tanpa preview
    } finally {
      setIsLoadingNimPreview(false)
    }
  }

  const handleGenerateNim = async () => {
    setIsGeneratingNim(true)
    try {
      const teacherIds = selectedTeacherIds.size > 0 ? Array.from(selectedTeacherIds) : undefined
      const res = await teacherApi.bulkGenerateNim(teacherIds)
      if (res.success === false) {
        toast.error(res.message)
        setIsGenerateNimOpen(false)
        return
      }
      setGenerateNimResult(res.results || [])
      toast.success(res.message || `Berhasil generate ${res.results?.length || 0} NIM baru.`)
      queryClient.invalidateQueries({ queryKey: ["teachers"] })
      setSelectedTeacherIds(new Set())
    } catch (err: any) {
      toast.error("Gagal generate NIM: " + (err.response?.data?.message || err.message))
    } finally {
      setIsGeneratingNim(false)
    }
  }

  const openAdd = () => {
    setIsEditMode(false)
    setFormData({ is_active: true, status: "GTY" })
    setIsAddOpen(true)
  }

  const openEdit = (teacher: Teacher) => {
    setIsEditMode(true)
    setFormData(teacher)
    setIsAddOpen(true)
  }

  const handleSave = async () => {
    if (!formData.nama) {
      toast.error("Nama wajib diisi!")
      return
    }
    try {
      const payload: Record<string, unknown> = {
        nama: formData.nama || null,
        nuptk: formData.nuptk || null,
        nip: formData.nip || null,
        nomor_induk_maarif: formData.nomor_induk_maarif || null,
        jenis_kelamin: formData.jenis_kelamin || null,
        tempat_lahir: formData.tempat_lahir || null,
        tanggal_lahir: formData.tanggal_lahir || null,
        pendidikan_terakhir: formData.pendidikan_terakhir || null,
        mapel: formData.mapel || null,
        unit_kerja: formData.unit_kerja || null,
        status: formData.status || null,
        phone_number: formData.phone_number || null,
        email: formData.email || null,
        tmt: formData.tmt || null,
        is_certified: formData.is_certified ?? false,
        is_active: formData.is_active ?? true,
        pdpkpnu: formData.pdpkpnu || null,
        kecamatan: formData.kecamatan || null,
        kelurahan: formData.kelurahan || null,
        photo_id: formData.photoId || null,
      }

      if (isEditMode && formData.id) {
        await updateMutation.mutateAsync({ id: formData.id, data: payload })
      } else {
        await teacherApi.create(payload)
        queryClient.invalidateQueries({ queryKey: ["teachers"] })
        toast.success("Berhasil menambah guru")
      }
      setIsAddOpen(false)
    } catch (e: any) {
      let errorMsg = e.message
      if (e.response?.data) {
        if (e.response.data.errors) {
          const firstError = Object.values(e.response.data.errors)[0] as string[]
          errorMsg = firstError[0]
        } else if (e.response.data.message) {
          errorMsg = e.response.data.message
        } else if (e.response.data.error) {
          errorMsg = e.response.data.error
        }
      }
      toast.error("Gagal menyimpan: " + errorMsg)
    }
  }

  return {
    queryClient,
    searchTerm,
    debouncedSearchTerm,
    setSearchTerm,
    filterKecamatan,
    setFilterKecamatan,
    filterSchool,
    setFilterSchool,
    filterStatus,
    setFilterStatus,
    activeFilter,
    setActiveFilter,
    currentPage,
    setCurrentPage,
    itemsPerPage,
    user,
    isOperator,
    isSuperAdmin,
    canEdit,
    schoolsData,
    teachersData,
    teachers,
    totalPages,
    isLoading,
    deleteMutation,
    updateMutation,
    selectedTeacherIds,
    setSelectedTeacherIds,
    toggleSelection,
    isAddOpen,
    setIsAddOpen,
    isEditMode,
    setIsEditMode,
    formData,
    setFormData,
    isImportModalOpen,
    setIsImportModalOpen,
    isDeleteAllOpen,
    setIsDeleteAllOpen,
    isExporting,
    setIsExporting,
    isDeduplicateOpen,
    setIsDeduplicateOpen,
    dryRunResult,
    setDryRunResult,
    manualSelections,
    setManualSelections,
    confirmDelete,
    setConfirmDelete,
    previews,
    setPreviews,
    isPreviewModalOpen,
    setIsPreviewModalOpen,
    isCommitting,
    setIsCommitting,
    isGenerateOpen,
    setIsGenerateOpen,
    isGenerating,
    generateResult,
    isGenerateNimOpen,
    setIsGenerateNimOpen,
    isGeneratingNim,
    generateNimResult,
    nimPreviewList,
    isLoadingNimPreview,
    handleGenerateAccounts,
    handleOpenGenerateNim,
    handleGenerateNim,
    openAdd,
    openEdit,
    handleSave,
  }
}
