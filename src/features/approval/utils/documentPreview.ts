import { API_BASE_URL } from "@/lib/api"

export async function fetchDocumentBlob(rawUrl: string): Promise<{ blob: Blob; mimeType: string }> {
  const token = localStorage.getItem('auth_token')
  const headers: Record<string, string> = {}
  if (token) {
    headers['Authorization'] = `Bearer ${token}`
  }

  const urlsToTry: string[] = []
  if (rawUrl.startsWith('http://') || rawUrl.startsWith('https://')) {
    urlsToTry.push(rawUrl)
    try {
      const parsed = new URL(rawUrl)
      const pathPart = parsed.pathname
        .replace(/^\/api\/minio\//, '')
        .replace(/^\/api\/files\/view\//, '')
        .replace(/^\/+/, '')
      if (pathPart) {
        urlsToTry.push(`${API_BASE_URL}/minio/${pathPart}`)
        urlsToTry.push(`${API_BASE_URL}/files/view/${pathPart}`)
      }
    } catch {
      // ignore invalid URL parse
    }
  } else {
    const clean = rawUrl.replace(/^\/+/, '').replace(/^api\/minio\//, '').replace(/^api\/files\/view\//, '')
    urlsToTry.push(`${API_BASE_URL}/minio/${clean}`)
    urlsToTry.push(`${API_BASE_URL}/files/view/${clean}`)
  }

  let lastError: unknown = null
  for (const url of urlsToTry) {
    try {
      const res = await fetch(url, { headers })
      if (res.ok) {
        const blob = await res.blob()
        const mimeType = res.headers.get('content-type') || blob.type || 'application/octet-stream'
        return { blob, mimeType }
      }
    } catch (e) {
      lastError = e
    }
  }

  throw lastError || new Error("Gagal mengunduh berkas dokumen.")
}

export function resolveViewerUrl(rawUrl: string): string {
  const token = localStorage.getItem('auth_token')
  let finalUrl = rawUrl
  if (!finalUrl.startsWith('http://') && !finalUrl.startsWith('https://')) {
    const clean = finalUrl.replace(/^\/+/, '').replace(/^api\/minio\//, '')
    finalUrl = `${API_BASE_URL}/minio/${clean}`
  }
  if (token && !finalUrl.includes('token=')) {
    finalUrl += (finalUrl.includes('?') ? '&' : '?') + `token=${encodeURIComponent(token)}`
  }
  return finalUrl
}
