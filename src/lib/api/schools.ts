import { apiClient } from './client';

export interface School {
  id: number;
  nama: string;
  kecamatan?: string;
  nsm?: string;
  npsn?: string;
  alamat?: string;
  telepon?: string;
  email?: string;
  jenjang?: string;
  status?: string;
  jumlah_siswa_manual?: number | null;
  kepala_madrasah?: string;
  kepala_whatsapp?: string;
  created_at?: string;
  updated_at?: string;
}

export interface SchoolReadinessItem {
  id: number;
  nama: string;
  nsm?: string;
  npsn?: string;
  npsm_nu?: string;
  jenjang?: string;
  kecamatan?: string;
  alamat?: string;
  telepon?: string;
  email?: string;
  kepala_madrasah?: string;
  kepala_whatsapp?: string;
  status_jamiyyah?: string;
  jumlah_siswa_manual?: number | null;
  jumlah_siswa_per_kelas?: Record<string, number> | null;
  detail_students_per_kelas?: Record<string, number> | null;
  teachers_count: number;
  students_detail_count: number;
  effective_students_count: number;
  student_source: 'detail' | 'manual' | 'empty';
  completeness_status: 'complete' | 'teachers_only' | 'students_only' | 'empty';
}

export interface SchoolReadinessSummary {
  total_schools: number;
  complete_count: number;
  incomplete_count: number;
  teachers_only_count: number;
  students_only_count: number;
  empty_count: number;
  using_manual_count: number;
  completion_percentage: number;
}

export interface SchoolReadinessResponse {
  summary: SchoolReadinessSummary;
  data: SchoolReadinessItem[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export const dashboardApi = {
  getStats: () => apiClient.get('/dashboard/stats').then((r) => r.data),
  getSchoolStats: () => apiClient.get('/dashboard/school-stats').then((r) => r.data),
  getCharts: () => apiClient.get('/dashboard/charts').then((r) => r.data),
  getSkStatistics: (unitKerja?: string) =>
    apiClient.get('/dashboard/sk-statistics', { params: { unit_kerja: unitKerja } }).then((r) => r.data),
  getSkTrend: (months: number = 6, unitKerja?: string) =>
    apiClient.get('/dashboard/sk-trend', { params: { months, unit_kerja: unitKerja } }).then((r) => r.data),
  getSchoolBreakdown: () => apiClient.get('/dashboard/school-breakdown').then((r) => r.data),
};

export const schoolApi = {
  list: async (params?: { search?: string } & Record<string, any>): Promise<School[]> => {
    try {
      const response = await apiClient.get('/schools/autocomplete', { params });
      return response.data;
    } catch (error) {
      console.error('Failed to fetch schools:', error);
      throw error;
    }
  },
  paginate: (params?: Record<string, any>) => apiClient.get('/schools', { params }).then((r) => r.data),
  get: (id: number) => apiClient.get(`/schools/${id}`).then((r) => r.data),
  create: (data: any) => apiClient.post('/schools', data).then((r) => r.data),
  update: (id: number, data: any) =>
    apiClient.put(`/schools/${id}`, data, { timeout: 60000 }).then((r) => r.data?.data ?? r.data),
  delete: (id: number) => apiClient.delete(`/schools/${id}`).then((r) => r.data),
  profile: () => apiClient.get('/schools/profile/me').then((r) => r.data),
  import: (schools: any[]) => apiClient.post('/schools/import', { schools }).then((r) => r.data),
  deleteAll: () => apiClient.delete('/schools/delete-all').then((r) => r.data),
  generateAccounts: (schoolId?: number) =>
    apiClient.post('/schools/generate-accounts', schoolId ? { school_id: schoolId } : {}).then((r) => r.data),
  toggleSkSubmission: (schoolId: number, unlocked: boolean | null) =>
    apiClient.patch(`/schools/${schoolId}/sk-submission-unlock`, { sk_submission_unlocked: unlocked }).then((r) => r.data),
  resetAllSkSubmission: () => apiClient.patch('/schools/sk-submission-reset-all').then((r) => r.data),
  getDataReadiness: (params?: {
    search?: string;
    kecamatan?: string;
    jenjang?: string;
    status?: string;
    page?: number;
    per_page?: number;
  }): Promise<SchoolReadinessResponse> => apiClient.get('/schools/data-readiness', { params }).then((r) => r.data),
  updateManualStudents: (
    schoolId: number,
    count: number | null,
    perClass?: Record<string, number> | null
  ): Promise<{ success: boolean; message: string; data: any }> =>
    apiClient
      .patch(`/schools/${schoolId}/manual-students`, {
        jumlah_siswa_manual: count,
        jumlah_siswa_per_kelas: perClass,
      })
      .then((r) => r.data),
};
