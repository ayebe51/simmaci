export interface TeacherCandidate {
  id: number
  nama: string
  nip?: string
  nuptk?: string
  nomor_permohonan?: string
  tanggal_permohonan?: string
  unit_kerja?: string
  status?: string
  tmt?: string
  tempat_lahir?: string
  tanggal_lahir?: string
  pendidikan_terakhir?: string
  pangkat?: string
  golongan?: string
  mapel?: string
  kecamatan?: string
  status_kepegawaian?: string
  nomor_induk_maarif?: string
  [key: string]: unknown
}

export interface FailedSyncItem {
  id: number
  nama: string
  nomorSk: string
  syncPayload: {
    nomor_sk: string
    status: string
    tanggal_penetapan: string
    tahun_ajaran: string
    file_url: string
  }
  teacherId?: number
  errorMsg: string
}

export const toTitleCase = (str: string): string =>
  str.replace(/\w\S*/g, (text) => text.charAt(0).toUpperCase() + text.substring(1).toLowerCase())

export function base64DataURLToArrayBuffer(dataURL: string) {
  const base64Regex = /^data:image\/(png|jpg|svg|svg\+xml);base64,/
  if (!base64Regex.test(dataURL)) return false
  const stringBase64 = dataURL.replace(base64Regex, "")
  const binaryString =
    typeof window !== "undefined" ? window.atob(stringBase64) : Buffer.from(stringBase64, "base64").toString("binary")
  const len = binaryString.length
  const bytes = new Uint8Array(len)
  for (let i = 0; i < len; i++) {
    bytes[i] = binaryString.charCodeAt(i)
  }
  return bytes.buffer
}

export const toRoman = (num: number): string => {
  const roman: Record<string, number> = {
    M: 1000,
    CM: 900,
    D: 500,
    CD: 400,
    C: 100,
    XC: 90,
    L: 50,
    XL: 40,
    X: 10,
    IX: 9,
    V: 5,
    IV: 4,
    I: 1,
  }
  let str = ""
  let remaining = num
  for (const key of Object.keys(roman)) {
    while (remaining >= roman[key]) {
      str += key
      remaining -= roman[key]
    }
  }
  return str
}

export const formatAlasanPemberhentian = (alasan?: string): string => {
  const labels: Record<string, string> = {
    pengunduran_diri: "Pengunduran Diri",
    pensiun: "Pensiun",
    meninggal_dunia: "Meninggal Dunia",
    pelanggaran_disiplin: "Pelanggaran Disiplin",
    habis_kontrak: "Habis Kontrak",
    lainnya: "Lainnya",
  }
  return alasan ? (labels[alasan] ?? alasan) : "-"
}

export function resolveSuratPermohonanUrl(url: string): string {
  if (!url) return url
  if (url.includes("/api/files/view/")) return url

  const apiUrl = import.meta.env.VITE_API_URL || "http://localhost:8000/api"

  if (!url.startsWith("http://") && !url.startsWith("https://")) {
    const path = url.replace(/^\/?(storage\/|api\/minio\/)?/, "")
    return `${apiUrl}/files/view/${path.split("/").map(encodeURIComponent).join("/")}`
  }

  try {
    const urlObj = new URL(url)
    const path = urlObj.pathname.replace(/^\/?(storage\/|api\/minio\/)?/, "")
    return `${apiUrl}/files/view/${path.split("/").map(encodeURIComponent).join("/")}`
  } catch {
    return url
  }
}
