import { cn } from "@/lib/utils"
import { Button } from "@/components/ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card"
import { Input } from "@/components/ui/input"
import { Label } from "@/components/ui/label"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { Textarea } from "@/components/ui/textarea"
import { ArrowLeft, Save, FileText, Upload, Loader2, Download, AlertTriangle, CheckCircle, Crown, Award, FilePlus } from "lucide-react"
import { toast } from "sonner"
import SoftPageHeader from "@/components/ui/SoftPageHeader"
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs"
import { BulkSkSubmission } from "./components/BulkSkSubmission"
import { SchoolAutocomplete } from "./components/SchoolAutocomplete"
import { Badge } from "@/components/ui/badge"
import { ALASAN_PEMBERHENTIAN_OPTIONS } from "./utils/skSubmissionSchema"
import { useSkSubmission } from "./hooks/useSkSubmission"

export default function SkSubmissionPage() {
  const {
    navigate,
    form,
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
  } = useSkSubmission()

  return (
    <div className="max-w-4xl mx-auto space-y-6 relative pb-10">
      <SoftPageHeader
        title="Pengajuan SK Guru & Tendik"
        description="Pusat permohonan SK penetapan/perpanjangan Guru & Tendik"
        category="PUSAT SK"
        icon={<FilePlus className="w-6 h-6 text-emerald-600" />}
        actions={[
          ...(suratPermohonanTemplate?.file_url ? [
            {
              label: "Unduh Template Surat Resmi",
              onClick: handleDownloadTemplate,
              variant: "outline" as const,
              icon: <Download className="h-4 w-4 text-amber-600" />
            }
          ] : [])
        ]}
      />

      {/* Banner informasi pengajuan SK berdasarkan jenjang */}
      {isOperator && schoolProfile && (() => {
        const jenjang = (schoolProfile.jenjang || "").toUpperCase()
        const isRaTk = jenjang === "RA" || jenjang === "TK" || jenjang.includes("RA") || jenjang.includes("TK")

        if (isRaTk) {
          return (
            <div className="flex items-start gap-4 bg-emerald-50 border border-emerald-200 rounded-2xl px-6 py-4">
              <div className="flex-shrink-0 w-10 h-10 rounded-xl bg-emerald-100 flex items-center justify-center mt-0.5">
                <CheckCircle className="h-5 w-5 text-emerald-600" />
              </div>
              <div>
                <p className="text-sm font-black text-emerald-900 uppercase tracking-wide">Pengajuan SK Dibuka</p>
                <p className="text-xs text-emerald-700 mt-1 leading-relaxed">
                  Pengajuan SK untuk jenjang <strong>RA/TK</strong> saat ini <strong>dibuka</strong>. Silakan ajukan melalui formulir di bawah.
                </p>
              </div>
            </div>
          )
        }

        if (schoolProfile.sk_submission_unlocked === true) {
          // Admin sudah membuka khusus untuk madrasah ini
          return (
            <div className="flex items-start gap-4 bg-blue-50 border border-blue-200 rounded-2xl px-6 py-4">
              <div className="flex-shrink-0 w-10 h-10 rounded-xl bg-blue-100 flex items-center justify-center mt-0.5">
                <CheckCircle className="h-5 w-5 text-blue-600" />
              </div>
              <div>
                <p className="text-sm font-black text-blue-900 uppercase tracking-wide">Pengajuan Diizinkan oleh LP Ma'arif NU Cilacap</p>
                <p className="text-xs text-blue-700 mt-1 leading-relaxed">
                  Madrasah ini telah mendapatkan izin khusus dari pengurus LP Ma'arif NU Cilacap untuk mengajukan SK. Silakan lanjutkan pengajuan.
                </p>
              </div>
            </div>
          )
        }

        // MI ke atas, dikunci
        return (
          <div className="flex items-start gap-4 bg-red-50 border border-red-200 rounded-2xl px-6 py-4">
            <div className="flex-shrink-0 w-10 h-10 rounded-xl bg-red-100 flex items-center justify-center mt-0.5">
              <AlertTriangle className="h-5 w-5 text-red-600" />
            </div>
            <div>
              <p className="text-sm font-black text-red-900 uppercase tracking-wide">
                Pengajuan SK Ditutup — Per 1 Juli 2026
              </p>
              <p className="text-xs text-red-700 mt-1 leading-relaxed">
                Pengajuan SK untuk jenjang <strong>{schoolProfile.jenjang || "MI ke atas"}</strong> telah ditutup per <strong>1 Juli 2026</strong>.
                Apabila memiliki keperluan mendesak, silakan hubungi pengurus <strong>LP Ma'arif NU Cilacap</strong> untuk mendapatkan izin pengajuan.
              </p>
            </div>
          </div>
        )
      })()}

      <Tabs defaultValue="single" value={activeTab} onValueChange={setActiveTab} className="w-full">
        <TabsList className="bg-slate-100 p-1 rounded-2xl h-auto mb-8">
          <TabsTrigger value="single" className="rounded-xl px-10 py-3 text-xs font-black uppercase tracking-widest data-[state=active]:bg-white data-[state=active]:text-blue-600 data-[state=active]:shadow-sm">Input Satuan</TabsTrigger>
          <TabsTrigger value="collective" className="rounded-xl px-10 py-3 text-xs font-black uppercase tracking-widest data-[state=active]:bg-white data-[state=active]:text-blue-600 data-[state=active]:shadow-sm">Import Kolektif (Excel)</TabsTrigger>
        </TabsList>
        <TabsContent value="single">
          <Card className="border-0 shadow-sm bg-white rounded-[2.5rem] overflow-hidden">
            <CardHeader className="px-10 pt-10 pb-2">
                <CardTitle className="text-xl font-black text-slate-800 uppercase tracking-tight flex items-center gap-3">
                    Formulir Elektronik
                </CardTitle>
                <CardDescription className="text-sm font-medium text-slate-400 pt-1">Mohon isi data calon penerima SK dengan lengkap sesuai berkas fisik.</CardDescription>
            </CardHeader>
            <CardContent className="p-10">
              <form onSubmit={form.handleSubmit(onSubmit, (errors) => {
                const firstError = Object.values(errors)[0]
                if (firstError?.message) toast.error(firstError.message as string)
              })} className="space-y-10">
                <div className="grid gap-8 md:grid-cols-2">
                    <div className="space-y-3">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">Jenis SK yang Diajukan</Label>
                        <Select onValueChange={(val) => form.setValue("jenisSk", val)}>
                            <SelectTrigger className="h-12 rounded-xl bg-slate-50 border-0 focus:ring-blue-500 font-bold text-slate-700">
                                <SelectValue placeholder="Pilih Jenis SK" />
                            </SelectTrigger>
                            <SelectContent className="rounded-xl">
                                <SelectItem value="SK Guru Tetap Yayasan">SK Guru Tetap Yayasan (GTY)</SelectItem>
                                <SelectItem value="SK Guru Tidak Tetap">SK Guru Tidak Tetap (GTT)</SelectItem>
                                <SelectItem value="SK Tenaga Kependidikan">SK Tenaga Kependidikan</SelectItem>
                                <SelectItem value="SK Perubahan Status">SK Perubahan Status (Tendik ke Guru)</SelectItem>
                                <SelectItem value="SK Pemberhentian">SK Pemberhentian</SelectItem>
                            </SelectContent>
                        </Select>
                        <p className="text-[9px] text-slate-400 font-medium italic">
                            Untuk SK Kepala Madrasah, gunakan menu "Pengajuan Kepala" di Manajemen SDM
                        </p>
                    </div>
                    <div className="space-y-3">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">Jenis Pengajuan</Label>
                        <div className="flex gap-4">
                            {["new", "renew"].map((v) => (
                                <label key={v} className="flex-1 flex items-center justify-center h-12 rounded-xl border-2 border-slate-100 bg-white cursor-pointer transition-all has-[:checked]:bg-blue-50 has-[:checked]:border-blue-600">
                                    <input type="radio" value={v} {...form.register("jenisPengajuan")} className="hidden" />
                                    <span className="text-xs font-black uppercase tracking-widest text-slate-500 group-checked:text-blue-600">{v === 'new' ? 'Baru' : 'Perpanjangan'}</span>
                                </label>
                            ))}
                        </div>
                    </div>

                    {/* ── SK Perubahan Status Selector & Info Box ── */}
                    {isPerubahanStatus && (
                      <div className="md:col-span-2 space-y-6 border-l-4 border-blue-600 pl-6 py-4 bg-blue-50/50 rounded-r-2xl border border-blue-100">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <div>
                            <p className="text-xs font-black uppercase text-blue-700 tracking-wider">Perubahan Status Tendik ke Guru</p>
                            <p className="text-[11px] text-slate-500">Pilih Tendik aktif untuk mengisi otomatis identitas, TMT, dan nomor SK lama.</p>
                          </div>
                          {calculatedStatus && (
                            <Badge className={calculatedStatus === "GTY" ? "bg-emerald-600 text-white font-bold" : "bg-amber-600 text-white font-bold"}>
                              Status Otomatis: {calculatedStatus === "GTY" ? "Guru Tetap Yayasan (GTY)" : "Guru Tidak Tetap (GTT)"}
                            </Badge>
                          )}
                        </div>

                        <div className="space-y-3">
                          <Label className="text-[10px] font-black uppercase text-slate-500 tracking-widest">
                            Pilih Tendik yang Mengajukan <span className="text-blue-600">*</span>
                          </Label>
                          <Select onValueChange={handleSelectTendik}>
                            <SelectTrigger className="h-12 rounded-xl bg-white border border-slate-200 focus:ring-blue-500 font-bold text-slate-700">
                              <SelectValue placeholder="Pilih Tendik dari daftar madrasah..." />
                            </SelectTrigger>
                            <SelectContent className="rounded-xl max-h-60">
                              {tendikList.length === 0 ? (
                                <SelectItem value="none" disabled>Tidak ada data Tendik aktif</SelectItem>
                              ) : (
                                tendikList.map((t) => (
                                  <SelectItem key={t.id} value={String(t.id)}>
                                    {t.nama} {t.nomor_induk_maarif ? `(NIM: ${t.nomor_induk_maarif})` : ''}
                                  </SelectItem>
                                ))
                              )}
                            </SelectContent>
                          </Select>
                        </div>

                        <div className="grid gap-4 md:grid-cols-2">
                          <div className="space-y-2">
                            <Label className="text-[10px] font-black uppercase text-slate-500 tracking-widest">
                              Nomor SK Tendik Lama (Dicabut) <span className="text-blue-600">*</span>
                            </Label>
                            <Input
                              {...form.register("nomor_sk_lama")}
                              placeholder="Cth: 447/PC.L/A.II/H-34.B/24.29/5/7/2025"
                              className="h-12 rounded-xl bg-white border border-slate-200 focus:ring-blue-500 font-mono font-bold"
                            />
                            {form.formState.errors.nomor_sk_lama && (
                              <p className="text-xs text-red-500 font-medium">{form.formState.errors.nomor_sk_lama.message}</p>
                            )}
                            <p className="text-[9px] text-slate-400">
                              Nomor SK ini akan dicantumkan pada klausul pencabutan di surat keputusan baru.
                            </p>
                          </div>

                          <div className="space-y-2">
                            <Label className="text-[10px] font-black uppercase text-slate-500 tracking-widest">
                              Gelar Baru
                            </Label>
                            <Input
                              {...form.register("gelar_baru")}
                              onChange={(e) => {
                                const g = e.target.value
                                form.setValue("gelar_baru", g)
                                const currentNama = form.getValues("nama") || ""
                                if (g && !currentNama.includes(g)) {
                                  const base = currentNama.split(',')[0].trim()
                                  form.setValue("nama", `${base}, ${g}`)
                                }
                              }}
                              placeholder="Cth: S.Pd."
                              className="h-12 rounded-xl bg-white border border-slate-200 focus:ring-blue-500 font-bold"
                            />
                            <p className="text-[9px] text-slate-400">
                              Gelar akan otomatis ditambahkan ke kolom nama lengkap.
                            </p>
                          </div>
                        </div>

                        {calculatedStatus && (
                          <div className="p-3 bg-white rounded-xl border border-blue-200 text-xs text-slate-700 space-y-1">
                            <p className="font-bold text-blue-700">Penetapan Otomatis Berdasarkan TMT:</p>
                            <p>
                              TMT terdata: <span className="font-mono font-bold">{form.watch("tmt") || "-"}</span>. Karena masa kerja{' '}
                              <span className="font-bold">{calculatedStatus === "GTY" ? "≥ 2 tahun" : "< 2 tahun"}</span>, SK ini otomatis diterbitkan sebagai{' '}
                              <span className="font-bold text-blue-700">{calculatedStatus === "GTY" ? "Guru Tetap Yayasan (GTY)" : "Guru Tidak Tetap (GTT)"}</span>.
                            </p>
                          </div>
                        )}
                      </div>
                    )}

                    <div className="space-y-3 md:col-span-2">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">Nama Lengkap & Gelar</Label>
                        <Input placeholder="Cth: Ahmad Subagyo, S.Pd" {...form.register("nama")} className="h-12 rounded-xl bg-slate-50 border-0 focus:ring-blue-500 font-bold" />
                    </div>

                    <div className="space-y-3">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">NIY/NUPTK (Jika ada)</Label>
                        <Input placeholder="Cth: 198001.." {...form.register("nuptk")} className="h-12 rounded-xl bg-slate-50 border-0 focus:ring-blue-500 font-mono" />
                    </div>
                    <div className="space-y-3">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">Jabatan</Label>
                        <Input placeholder="Cth: Guru Mapel, Kamad..." {...form.register("jabatan")} className="h-12 rounded-xl bg-slate-50 border-0 focus:ring-blue-500 font-bold" />
                    </div>

                    <div className="space-y-3">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">Tempat Lahir</Label>
                        <Input placeholder="Kota Kelahiran" {...form.register("tempat_lahir")} className="h-12 rounded-xl bg-slate-50 border-0 focus:ring-blue-500" />
                    </div>
                    <div className="space-y-3">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">NIM (Nomor Induk Maarif)</Label>
                        <Input placeholder="Cth: 113400139" {...form.register("nomor_induk_maarif")} className="h-12 rounded-xl bg-slate-50 border-0 focus:ring-blue-500 font-mono" maxLength={20} />
                        {form.formState.errors.nomor_induk_maarif && (
                          <p className="text-xs text-red-500 font-medium">{form.formState.errors.nomor_induk_maarif.message}</p>
                        )}
                    </div>
                    <div className="space-y-3">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">Tanggal Lahir</Label>
                        <Input type="date" {...form.register("tanggal_lahir")} className="h-12 rounded-xl bg-slate-50 border-0 focus:ring-blue-500" />
                    </div>

                    <div className="space-y-3">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">Unit Kerja / Madrasah</Label>
                        {isSuperAdmin ? (
                          // Super admin can type freely to create new schools
                          <div className="space-y-2">
                            <Input
                              {...form.register("unit_kerja")}
                              placeholder="Nama Madrasah"
                              className={cn(
                                "h-12 rounded-xl bg-slate-50 border-0 focus:ring-blue-500 font-bold",
                                form.formState.errors.unit_kerja && "border-red-500 border-2"
                              )}
                            />
                            {form.formState.errors.unit_kerja && (
                              <p className="text-xs text-red-500 font-medium">
                                {form.formState.errors.unit_kerja.message}
                              </p>
                            )}
                          </div>
                        ) : (
                          // Operator uses autocomplete, pre-populated and disabled if they have an assigned school
                          <SchoolAutocomplete
                            value={form.watch("unit_kerja") || ""}
                            onChange={(value) => form.setValue("unit_kerja", value, { shouldValidate: true })}
                            disabled={isOperator && !!schoolProfile?.nama}
                            placeholder={isOperator ? (schoolProfile?.nama || "Memuat...") : "Pilih Madrasah"}
                            error={form.formState.errors.unit_kerja?.message}
                          />
                        )}
                    </div>
                    <div className="space-y-3">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">Pendidikan Terakhir</Label>
                        <Select onValueChange={(val) => form.setValue("pendidikan_terakhir", val)}>
                            <SelectTrigger className="h-12 rounded-xl bg-slate-50 border-0 focus:ring-blue-500 font-bold">
                                <SelectValue placeholder="Pilih Pendidikan" />
                            </SelectTrigger>
                            <SelectContent className="rounded-xl">
                                {["S3", "S2", "S1", "D4", "D3", "D2", "D1", "SMA/MA", "SMP"].map(v => <SelectItem key={v} value={v}>{v}</SelectItem>)}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="space-y-3">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">TMT (Tanggal Mulai Tugas)</Label>
                        <Input type="date" {...form.register("tmt")} className="h-12 rounded-xl bg-slate-50 border-0 focus:ring-blue-500" />
                    </div>

                    <div className="space-y-3 flex flex-col">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest mb-3">Dokumen Permohonan (PDF/JPG)</Label>
                        <div onClick={() => fileInputRef.current?.click()} className="flex-1 flex flex-col items-center justify-center border-2 border-dashed border-slate-100 rounded-2xl bg-slate-50 hover:bg-slate-100 cursor-pointer transition-all p-6">
                            {isUploading ? <Loader2 className="h-6 w-6 animate-spin text-blue-600" /> : selectedFile ? (
                                <div className="text-center font-bold text-blue-600">
                                    <FileText className="h-8 w-8 mx-auto mb-2" />
                                    <span className="text-[10px] uppercase truncate block max-w-[150px]">{selectedFile.name}</span>
                                </div>
                            ) : (
                                <div className="text-center text-slate-400">
                                    <Upload className="h-8 w-8 mx-auto mb-2 opacity-20" />
                                    <span className="text-[10px] font-black uppercase tracking-widest">Upload Berkas</span>
                                </div>
                            )}
                            <Input type="file" accept=".pdf" ref={fileInputRef} className="hidden" onChange={handleFileChange} />
                        </div>
                    </div>

                    <div className="space-y-3">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">Nomor Surat Permohonan</Label>
                        <Input placeholder="Cth: 001/MTs.NU/VII/2025" {...form.register("nomor_surat_permohonan")} className="h-12 rounded-xl bg-slate-50 border-0 focus:ring-blue-500 font-bold" />
                    </div>

                    <div className="space-y-3">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">Tanggal Surat Permohonan</Label>
                        <Input type="date" {...form.register("tanggal_surat_permohonan")} className="h-12 rounded-xl bg-slate-50 border-0 focus:ring-blue-500" />
                    </div>

                    <div className="md:col-span-2 space-y-3">
                        <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">Keterangan / Catatan</Label>
                        <Textarea placeholder="Berikan catatan tambahan jika diperlukan..." {...form.register("keterangan")} className="rounded-xl bg-slate-50 border-0 focus:ring-blue-500 min-h-[120px]" />
                    </div>

                    {/* ── SK Pemberhentian Fields ── */}
                    {isPemberhentian && (
                      <div className="md:col-span-2 space-y-6 border-l-2 border-red-200 pl-6 py-2">
                        <p className="text-xs font-black uppercase text-red-500 tracking-widest">Detail Pemberhentian</p>

                        {/* Alasan Pemberhentian */}
                        <div className="space-y-3">
                          <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">
                            Alasan Pemberhentian <span className="text-red-500">*</span>
                          </Label>
                          <Select onValueChange={(val) => form.setValue("alasan_pemberhentian", val, { shouldValidate: true })}>
                            <SelectTrigger className="h-12 rounded-xl bg-slate-50 border-0 focus:ring-red-500 font-bold text-slate-700">
                              <SelectValue placeholder="Pilih alasan pemberhentian..." />
                            </SelectTrigger>
                            <SelectContent className="rounded-xl">
                              {ALASAN_PEMBERHENTIAN_OPTIONS.map((opt) => (
                                <SelectItem key={opt.value} value={opt.value}>{opt.label}</SelectItem>
                              ))}
                            </SelectContent>
                          </Select>
                          {form.formState.errors.alasan_pemberhentian && (
                            <p className="text-xs text-red-500 font-medium">{form.formState.errors.alasan_pemberhentian.message as string}</p>
                          )}
                        </div>

                        {/* Keterangan (hanya jika alasan = lainnya) */}
                        {watchedAlasan === 'lainnya' && (
                          <div className="space-y-3">
                            <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">
                              Keterangan <span className="text-red-500">*</span>
                            </Label>
                            <Textarea
                              {...form.register("keterangan_pemberhentian")}
                              placeholder="Jelaskan alasan pemberhentian secara lengkap..."
                              maxLength={1000}
                              className="rounded-xl bg-slate-50 border-0 focus:ring-red-500 min-h-[100px]"
                            />
                            {form.formState.errors.keterangan_pemberhentian && (
                              <p className="text-xs text-red-500 font-medium">{form.formState.errors.keterangan_pemberhentian.message as string}</p>
                            )}
                          </div>
                        )}

                        {/* Tanggal Efektif */}
                        <div className="space-y-3">
                          <Label className="text-[10px] font-black uppercase text-slate-400 tracking-widest">
                            Tanggal Efektif Pemberhentian <span className="text-red-500">*</span>
                          </Label>
                          <Input
                            type="date"
                            {...form.register("tanggal_efektif_pemberhentian")}
                            min={minPemberhentianDate}
                            className="h-12 rounded-xl bg-slate-50 border-0 focus:ring-red-500"
                          />
                          {form.formState.errors.tanggal_efektif_pemberhentian && (
                            <p className="text-xs text-red-500 font-medium">{form.formState.errors.tanggal_efektif_pemberhentian.message as string}</p>
                          )}
                        </div>
                      </div>
                    )}
                </div>

                <div className="flex justify-end gap-3 pt-10 border-t border-slate-50">
                    <Button type="button" variant="ghost" className="rounded-2xl h-12 px-8 font-black uppercase tracking-widest text-xs" onClick={() => navigate("/dashboard/sk")}>Batal</Button>
                    <Button
                      type="submit"
                      disabled={isSubmitting || isUploading || isSkLocked}
                      onClick={isSkLocked ? (e) => { e.preventDefault(); toast.error("Pengajuan SK ditutup. Hubungi LP Ma'arif NU Cilacap untuk izin.") } : undefined}
                      className="bg-blue-600 hover:bg-blue-700 text-white rounded-2xl h-12 px-10 font-black uppercase tracking-widest text-xs shadow-xl shadow-blue-100 disabled:opacity-50 disabled:cursor-not-allowed"
                    >
                        {isSubmitting ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Save className="mr-2 h-4 w-4" />}
                        {isSkLocked ? "Pengajuan Ditutup" : "Simpan & Ajukan"}
                    </Button>
                </div>
              </form>
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="collective">
          {isSkLocked ? (
            <Card className="border-0 shadow-sm bg-white rounded-[2.5rem] overflow-hidden">
              <CardContent className="flex flex-col items-center justify-center py-20 gap-4">
                <div className="w-16 h-16 bg-red-100 rounded-2xl flex items-center justify-center">
                  <AlertTriangle className="h-8 w-8 text-red-500" />
                </div>
                <div className="text-center">
                  <p className="font-black text-slate-800 uppercase tracking-tight">Pengajuan Ditutup</p>
                  <p className="text-xs text-slate-500 mt-2 max-w-xs leading-relaxed">
                    Import kolektif tidak tersedia karena pengajuan SK untuk madrasah ini telah ditutup per 1 Juli 2026.
                    Hubungi LP Ma'arif NU Cilacap untuk mendapatkan izin pengajuan.
                  </p>
                </div>
              </CardContent>
            </Card>
          ) : (
            <BulkSkSubmission />
          )}
        </TabsContent>
      </Tabs>
    </div>
  )
}
