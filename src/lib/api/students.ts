import { apiClient } from './client';

export const studentApi = {
  list: (params?: Record<string, any>) => apiClient.get('/students', { params }).then((r) => r.data),
  get: (id: number) => apiClient.get(`/students/${id}`).then((r) => r.data),
  create: (data: any) => apiClient.post('/students', data).then((r) => r.data),
  update: (id: number, data: any) => apiClient.put(`/students/${id}`, data).then((r) => r.data),
  delete: (id: number) => apiClient.delete(`/students/${id}`).then((r) => r.data),
  import: (students: any[]) => apiClient.post('/students/import', { students }, { timeout: 120000 }).then((r) => r.data),
  batchTransition: (payload: { school_id?: number; action: 'promote' | 'graduate'; student_ids?: number[] }) =>
    apiClient.post('/students/batch-transition', payload).then((r) => r.data),
  classes: (params?: { school_id?: number }) =>
    apiClient.get<string[]>('/students/classes', { params }).then((r) => r.data),
};

export const staffApi = {
  list: (params?: Record<string, any>) => apiClient.get('/staffs', { params }).then((r) => r.data),
  get: (id: number) => apiClient.get(`/staffs/${id}`).then((r) => r.data),
  create: (data: any) => apiClient.post('/staffs', data).then((r) => r.data),
  update: (id: number, data: any) => apiClient.put(`/staffs/${id}`, data).then((r) => r.data),
  delete: (id: number) => apiClient.delete(`/staffs/${id}`).then((r) => r.data),
  generateQr: (id: number) => apiClient.post(`/staffs/${id}/generate-qr`).then((r) => r.data),
  saveFace: (id: number, data: { face_descriptor: number[] }) => apiClient.post(`/staffs/${id}/face`, data).then((r) => r.data),
};
