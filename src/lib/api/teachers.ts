import { apiClient } from './client';

export const teacherApi = {
  list: (params?: Record<string, any>) => apiClient.get('/teachers', { params }).then((r) => r.data),
  get: (id: number) => apiClient.get(`/teachers/${id}`).then((r) => r.data),
  create: (data: any) => apiClient.post('/teachers', data).then((r) => r.data),
  update: (id: number, data: any) => apiClient.put(`/teachers/${id}`, data).then((r) => r.data),
  delete: (id: number) => apiClient.delete(`/teachers/${id}`).then((r) => r.data),
  import: (teachers: any[]) => apiClient.post('/teachers/import', { teachers }, { timeout: 120000 }).then((r) => r.data),
  importPreview: (teachers: any[]) => apiClient.post('/teachers/import/preview', { teachers }, { timeout: 120000 }).then((r) => r.data),
  importCommit: (teachers: any[]) => apiClient.post('/teachers/import/commit', { teachers }, { timeout: 120000 }).then((r) => r.data),
  deleteAll: () => apiClient.delete('/teachers/delete-all').then((r) => r.data),
  deduplicate: (dryRun = false, manualSelections: any[] = []) =>
    apiClient.post(`/teachers/deduplicate?dry_run=${dryRun ? 1 : 0}`, { manual_selections: manualSelections }).then((r) => r.data),
  generateAccounts: (teacherIds?: number[]) =>
    apiClient.post('/teachers/generate-accounts', { teacher_ids: teacherIds }).then((r) => r.data),
  export: (params?: Record<string, any>) =>
    apiClient.get('/teachers/export', { params, responseType: 'blob' }).then((r) => r.data),

  previewNim: (): Promise<{ nim: string; current_max: string | null }> =>
    apiClient.get('/teachers/nim/generate').then((r) => r.data),

  updateNim: (teacherId: number, nim: string): Promise<{ id: number; nama: string; nomor_induk_maarif: string }> =>
    apiClient.patch(`/teachers/${teacherId}/nim`, { nim }).then((r) => r.data),

  bulkGenerateNim: (teacherIds?: number[]): Promise<any> =>
    apiClient.post('/teachers/nim/bulk-generate', { teacher_ids: teacherIds }).then((r) => r.data),

  previewBulkNim: (teacherIds?: number[]): Promise<{ teachers: any[]; count: number }> =>
    apiClient.post('/teachers/nim/bulk-generate/preview', { teacher_ids: teacherIds }).then((r) => r.data),

  recalculateStatus: (params?: { dry_run?: boolean; school_id?: number }): Promise<any> =>
    apiClient.post('/teachers/recalculate-status', {}, { params }).then((r) => r.data),
};

export const nuptkApi = {
  list: (params?: Record<string, any>) => apiClient.get('/nuptk-submissions', { params }).then((r) => r.data),
  store: (data: any) => apiClient.post('/nuptk-submissions', data).then((r) => r.data),
  approve: (id: number, data: { nomor_surat_rekomendasi: string; tanggal_surat_rekomendasi: string }) =>
    apiClient.post(`/nuptk-submissions/${id}/approve`, data).then((r) => r.data),
  reject: (id: number, data: { rejection_reason: string }) =>
    apiClient.post(`/nuptk-submissions/${id}/reject`, data).then((r) => r.data),
};

export const mutationApi = {
  list: (params?: Record<string, any>) => apiClient.get('/teacher-mutations', { params }).then((r) => r.data),
  move: (data: { teacher_id: number; to_school_id: number; sk_number: string; reason?: string; effective_date: string }) =>
    apiClient.post('/teacher-mutations', data).then((r) => r.data),
};

export const headmasterApi = {
  list: (params?: Record<string, any>) => apiClient.get('/headmasters', { params }).then((r) => r.data),
  get: (id: number) => apiClient.get(`/headmasters/${id}`).then((r) => r.data),
  expiring: () => apiClient.get('/headmasters/expiring').then((r) => r.data),
  getNextNomor: () =>
    apiClient
      .get<{ last_seq: number; last_nomor_sk: string | null; next_seq: number; next_seq_formatted: string }>('/headmasters/next-nomor')
      .then((r) => r.data),
  create: (data: Record<string, any>) => apiClient.post('/headmasters', data).then((r) => r.data),
  approve: (id: number, data?: Record<string, any>) => apiClient.post(`/headmasters/${id}/approve`, data ?? {}).then((r) => r.data),
  reject: (id: number, data?: Record<string, any>) => apiClient.post(`/headmasters/${id}/reject`, data ?? {}).then((r) => r.data),
  update: (id: number, data: Record<string, any>) => apiClient.patch(`/headmasters/${id}`, data).then((r) => r.data),
  delete: (id: number) => apiClient.delete(`/headmasters/${id}`).then((r) => r.data),
};
