import { apiClient } from './client';

export const skApi = {
  list: (params?: Record<string, any>) => apiClient.get('/sk-documents', { params }).then((r) => r.data),
  get: (id: number) => apiClient.get(`/sk-documents/${id}`).then((r) => r.data),
  create: (data: any) => apiClient.post('/sk-documents', data).then((r) => r.data),
  update: (id: number, data: any) => apiClient.put(`/sk-documents/${id}`, data).then((r) => r.data),
  delete: (id: number) => apiClient.delete(`/sk-documents/${id}`).then((r) => r.data),
  bulkCreate: (documents: any[]) => apiClient.post('/sk-documents/bulk', { documents }).then((r) => r.data),
  submitRequest: (data: any) => apiClient.post('/sk-documents/submit-request', data).then((r) => r.data),
  bulkRequest: (data: {
    documents: any[];
    surat_permohonan_url: string;
    nomor_permohonan?: string;
    tanggal_permohonan?: string;
    meta?: Record<string, any>;
  }) => apiClient.post('/sk-documents/bulk-request', data, { timeout: 180000 }).then((r) => r.data),
  batchUpdateStatus: (ids: number[], status: string, rejectionReason?: string) =>
    apiClient.patch('/sk-documents/batch-status', { ids, status, rejection_reason: rejectionReason }).then((r) => r.data),
  getRevisions: () => apiClient.get('/sk-documents-revisions').then((r) => r.data),
  countByStatus: (params?: Record<string, any>) => apiClient.get('/sk-documents-count', { params }).then((r) => r.data),
  reserveNomor: (year: number, count: number = 1): Promise<{ next_nomor: number; next_nomor_str: string; year: number }> =>
    apiClient.post('/sk-documents/reserve-nomor', { year, count }).then((r) => r.data),
};

export const verificationApi = {
  verifyByCode: (code: string) => apiClient.get(`/verify/sk/${code}`).then((r) => r.data),
  verifyByNim: (nim: string) => apiClient.get(`/verify/teacher/${nim}`).then((r) => r.data),
  verifyByNisn: (nisn: string) => apiClient.get(`/verify/student/${nisn}`).then((r) => r.data),
  verifyBySk: (nomor: string) => apiClient.get(`/verify/sk/${nomor}`),
};

export const approvalApi = {
  getHistory: (documentId: string, documentType?: string) =>
    apiClient.get('/approval-history', { params: { document_id: documentId, document_type: documentType } }).then((r) => r.data),
};

export interface MissingSchoolItem {
  id: number;
  nama: string;
  npsn: string | null;
  jenjang: string | null;
  kecamatan: string | null;
  kepala_madrasah: string | null;
  telepon: string | null;
}

export interface SkBelumMengajukanResponse {
  total: number;
  kecamatan_list: string[];
  data: MissingSchoolItem[];
}

export interface SkBelumMengajukanParams {
  jenjang?: string;
  kecamatan?: string;
  search?: string;
  start_date?: string;
  end_date?: string;
}

export const reportApi = {
  teacherRekap: {
    list: (params?: Record<string, any>) => apiClient.get('/reports/teacher', { params }).then((r) => r.data),
  },
  teacherReport: (params?: {
    search?: string;
    status?: string;
    kecamatan?: string;
    is_certified?: string;
    is_active?: string;
    school_id?: number;
    per_page?: number;
  }) => apiClient.get('/reports/teacher', { params }).then((r) => r.data),
  skReport: (params?: Record<string, any>) => apiClient.get('/reports/sk', { params }).then((r) => r.data),
  skPerSekolah: (params?: {
    start_date?: string;
    end_date?: string;
    school_id?: number;
    jenis_sk?: string;
  }) => apiClient.get('/reports/sk-per-sekolah', { params }).then((r) => r.data),
  summary: () => apiClient.get('/reports/summary').then((r) => r.data),
  skBelumMengajukan: (params?: SkBelumMengajukanParams): Promise<SkBelumMengajukanResponse> =>
    apiClient.get('/reports/sk-belum-mengajukan', { params }).then((r) => r.data),
  exportSkBelumMengajukan: (params?: SkBelumMengajukanParams): Promise<Blob> =>
    apiClient.get('/reports/sk-belum-mengajukan/export', { params, responseType: 'blob' }).then((r) => r.data),
  blastSkBelumMengajukan: (params?: SkBelumMengajukanParams): Promise<any> =>
    apiClient.post('/reports/sk-belum-mengajukan/blast', params).then((r) => r.data),
};

export const skTemplateApi = {
  list: (params?: { sk_type?: string }) => apiClient.get('/sk-templates', { params }).then((r) => r.data),

  upload: (file: File, skType: string) => {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('sk_type', skType);
    return apiClient
      .post('/sk-templates', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      .then((r) => r.data);
  },

  activate: (id: number) => apiClient.post(`/sk-templates/${id}/activate`).then((r) => r.data),
  delete: (id: number) => apiClient.delete(`/sk-templates/${id}`).then((r) => r.data),
  downloadUrl: (id: number) => apiClient.get(`/sk-templates/${id}/download`, { responseType: 'blob' }).then((r) => r),
  downloadArrayBuffer: (id: number): Promise<ArrayBuffer> =>
    apiClient.get(`/sk-templates/${id}/download`, { responseType: 'arraybuffer' }).then((r) => r.data),

  getDownloadStreamUrl: (id: number): string => {
    const base = (import.meta.env.VITE_API_URL || 'http://localhost:8000/api').replace(/\/$/, '');
    return `${base}/sk-templates/${id}/download`;
  },

  getActive: (skType: string) => apiClient.get('/sk-templates/active', { params: { sk_type: skType } }).then((r) => r.data),
  getActiveSuratPermohonan: () =>
    apiClient.get('/sk-templates/active', { params: { sk_type: 'surat_permohonan' } }).then((r) => r.data),
};
