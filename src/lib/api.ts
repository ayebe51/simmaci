import axios, { AxiosInstance, InternalAxiosRequestConfig } from 'axios';

/**
 * Central API client for SIM Maarif — replaces all Convex hooks with REST API calls.
 *
 * Usage:
 *   import { apiClient } from '@/lib/api';
 *   const { data } = await apiClient.get('/teachers', { params: { search: 'Ahmad' } });
 */

export const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';
export const API_BASE_URL = API_URL;
export const API_STORAGE_URL = API_BASE_URL.replace('/api', '/storage');

export const getFileUrl = (path: string) => {
  if (!path) return '';
  if (path.startsWith('http')) return path;
  // If it starts with storage/, remove it as the base URL already includes it (usually)
  // or handle based on backend behavior. 
  // For Laravel, it's usually http://domain/storage/path
  const cleanPath = path.startsWith('/') ? path.substring(1) : path;
  return `${API_BASE_URL.replace('/api', '')}/${cleanPath}`;
};

const TOKEN_KEY = 'auth_token';
const USER_KEY = 'user_data';

// ── Axios Instance ──

export const apiClient: AxiosInstance = axios.create({
  baseURL: API_BASE_URL,
  headers: {
    'Content-Type': 'application/json',
    Accept: 'application/json',
  },
  timeout: 30000,
});

// ── Maintenance Mode Flag ──
export const MAINTENANCE_MODE = false; // Set to true to block all non-GET requests globally

// ── Request Interceptor: Attach Sanctum token & Maintenance Check ──

apiClient.interceptors.request.use((config: InternalAxiosRequestConfig) => {
  const token = localStorage.getItem(TOKEN_KEY);
  if (token && config.headers) {
    config.headers.Authorization = `Bearer ${token}`;
  }

  if (MAINTENANCE_MODE) {
    const method = config.method?.toUpperCase();
    // Allow GET requests, and allow Auth requests (login/logout)
    if (method !== 'GET' && !config.url?.includes('/auth/')) {
      return Promise.reject({ isMaintenance: true, message: "PEMBERITAHUAN: Sistem SIMMACI dinonaktifkan sementara untuk Mitigasi Darurat Serangan Siber Global (Zero-Day CVE-2026-109618 - NSA Alert). Tim Teknis sedang melakukan patching keamanan tingkat tinggi." });
    }
  }

  return config;
});

// ── Response Interceptor: Handle 401 & Auto-Retry for GET Requests ──
const MAX_GET_RETRIES = 2;

apiClient.interceptors.response.use(
  (response) => {
    // Skip unwrapping for blob/arraybuffer responses (file downloads)
    if (response.config.responseType === 'blob' || response.config.responseType === 'arraybuffer') {
      return response;
    }
    // If the response follows Requirement 6 (Standardized API Response)
    // and it was successful, we extract the nested 'data' field, preserving pagination if present.
    if (response.data && response.data.success === true && response.data.data !== undefined) {
      if (
        response.data.current_page !== undefined ||
        response.data.last_page !== undefined ||
        response.data.total !== undefined ||
        response.data.meta !== undefined
      ) {
        return {
          ...response,
          data: {
            data: response.data.data,
            current_page: response.data.current_page,
            last_page: response.data.last_page,
            per_page: response.data.per_page,
            total: response.data.total,
            meta: response.data.meta,
          },
        };
      }
      return {
        ...response,
        data: response.data.data,
      };
    }
    return response;
  },
  async (error) => {
    const config = error?.config;
    if (error.isMaintenance) {
      import('sonner').then(({ toast }) => {
        toast.error("⚠️ MAINTENANCE: " + error.message, { id: 'maintenance', duration: 4000 });
      });
      return Promise.reject(error);
    }

    if (error.response?.status === 401) {
      if (typeof window !== 'undefined' && !window.location.pathname.startsWith('/login')) {
        localStorage.removeItem(TOKEN_KEY);
        localStorage.removeItem(USER_KEY);
        import('sonner').then(({ toast }) => {
          toast.error('Sesi Anda telah berakhir. Silakan login kembali.', { id: 'session-expired', duration: 4000 });
        });
        window.location.href = '/login';
      }
      return Promise.reject(error);
    }

    // Auto-retry for idempotent GET requests on network glitch / gateway timeout
    const isGet = config?.method?.toUpperCase() === 'GET';
    const isNetworkOrTimeout =
      !error.response ||
      error.code === 'ECONNABORTED' ||
      error.code === 'ERR_NETWORK' ||
      error.code === 'ETIMEDOUT' ||
      [502, 503, 504].includes(error.response?.status);

    if (config && isGet && isNetworkOrTimeout) {
      config.__retryCount = config.__retryCount || 0;
      if (config.__retryCount < MAX_GET_RETRIES) {
        config.__retryCount += 1;
        const backoffDelay = Math.min(1000 * Math.pow(2, config.__retryCount - 1), 4000);
        console.warn(
          `[apiClient] Request GET ${config.url} gagal (${error.message || error.code}). Mencoba ulang (${config.__retryCount}/${MAX_GET_RETRIES}) dalam ${backoffDelay}ms...`
        );
        await new Promise((resolve) => setTimeout(resolve, backoffDelay));
        return apiClient(config);
      }
    }

    return Promise.reject(error);
  }
);

// ── Auth helpers ──

export const authApi = {
  async login(email: string, password: string) {
    const { data } = await apiClient.post('/auth/login', { email, password });
    localStorage.setItem(TOKEN_KEY, data.token);
    localStorage.setItem(USER_KEY, JSON.stringify(data.user));
    return data;
  },

  async register(payload: { email: string; name: string; password: string; role?: string; unit?: string }) {
    const { data } = await apiClient.post('/auth/register', payload);
    return data;
  },

  async getUser() {
    const { data } = await apiClient.get('/auth/me'); // [FIX P0-08] Canonical endpoint: /auth/me
    localStorage.setItem(USER_KEY, JSON.stringify(data));
    return data;
  },

  async changePassword(oldPassword: string, newPassword: string) {
    const { data } = await apiClient.post('/auth/change-password', {
      old_password: oldPassword,
      new_password: newPassword,
    });
    return data;
  },

  async logout() {
    try {
      await apiClient.post('/auth/logout');
    } finally {
      localStorage.removeItem(TOKEN_KEY);
      localStorage.removeItem(USER_KEY);
    }
  },

  getStoredUser() {
    const raw = localStorage.getItem(USER_KEY);
    if (!raw) return null;
    try {
      return JSON.parse(raw);
    } catch {
      return null;
    }
  },

  getToken() {
    return localStorage.getItem(TOKEN_KEY);
  },

  isAuthenticated() {
    return !!localStorage.getItem(TOKEN_KEY);
  },
};

// ── Dashboard API ──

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

// ── Teachers API ──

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
  deduplicate: (dryRun = false, manualSelections: any[] = []) => apiClient.post(`/teachers/deduplicate?dry_run=${dryRun ? 1 : 0}`, { manual_selections: manualSelections }).then((r) => r.data),
  generateAccounts: (teacherIds?: number[]) =>
    apiClient.post('/teachers/generate-accounts', { teacher_ids: teacherIds }).then((r) => r.data),
  export: (params?: Record<string, any>) =>
    apiClient.get('/teachers/export', { params, responseType: 'blob' }).then((r) => r.data),

  /**
   * Preview NIM berikutnya yang akan di-generate (tidak menyimpan).
   * Returns { nim: string; current_max: string | null }
   * Feature: nim-generator-sk
   */
  previewNim: (): Promise<{ nim: string; current_max: string | null }> =>
    apiClient.get('/teachers/nim/generate').then((r) => r.data),

  /**
   * Simpan NIM ke teacher record. Validasi global uniqueness dilakukan di backend.
   * Returns teacher object dengan nomor_induk_maarif yang sudah diupdate.
   * Feature: nim-generator-sk
   */
  updateNim: (teacherId: number, nim: string): Promise<{ id: number; nama: string; nomor_induk_maarif: string }> =>
    apiClient.patch(`/teachers/${teacherId}/nim`, { nim }).then((r) => r.data),

  bulkGenerateNim: (teacherIds?: number[]): Promise<any> =>
    apiClient.post('/teachers/nim/bulk-generate', { teacher_ids: teacherIds }).then((r) => r.data),

  /**
   * Preview daftar guru yang akan di-assign NIM oleh bulkGenerateNim (tidak menyimpan).
   * Returns { teachers: Teacher[], count: number }
   */
  previewBulkNim: (teacherIds?: number[]): Promise<{ teachers: any[]; count: number }> =>
    apiClient.post('/teachers/nim/bulk-generate/preview', { teacher_ids: teacherIds }).then((r) => r.data),

  recalculateStatus: (params?: { dry_run?: boolean; school_id?: number }): Promise<any> =>
    apiClient.post('/teachers/recalculate-status', {}, { params }).then((r) => r.data),
};


// ── Students API ──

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

// ── Staff API ──

export const staffApi = {
  list: (params?: Record<string, any>) => apiClient.get('/staffs', { params }).then((r) => r.data),
  get: (id: number) => apiClient.get(`/staffs/${id}`).then((r) => r.data),
  create: (data: any) => apiClient.post('/staffs', data).then((r) => r.data),
  update: (id: number, data: any) => apiClient.put(`/staffs/${id}`, data).then((r) => r.data),
  delete: (id: number) => apiClient.delete(`/staffs/${id}`).then((r) => r.data),
  generateQr: (id: number) => apiClient.post(`/staffs/${id}/generate-qr`).then((r) => r.data),
  saveFace: (id: number, data: { face_descriptor: number[] }) => apiClient.post(`/staffs/${id}/face`, data).then((r) => r.data),
};

export const staffAttendanceApi = {
  list: (params?: Record<string, any>) => apiClient.get('/staff-attendances', { params }).then((r) => r.data),
  manualRecord: (data: any) => apiClient.post('/staff-attendances/manual', data).then((r) => r.data),
  scan: (data: { qr_code: string; latitude: number; longitude: number; photo?: string; jenis_absen?: string; keterangan?: string }) => 
    apiClient.post('/public/attendance/staff-scan', data).then((r) => r.data),
  checkQr: (data: { qr_code: string }) => apiClient.post('/public/attendance/staff-check-qr', data).then((r) => r.data),
  getSettings: () => apiClient.get('/public/attendance/staff-settings').then((r) => r.data),
};

// ── Schools API ──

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

export const schoolApi = {
  /**
   * List schools with optional search parameter for autocomplete
   * Returns flat array from /schools/autocomplete endpoint
   */
  list: async (params?: { search?: string } & Record<string, any>): Promise<School[]> => {
    try {
      const response = await apiClient.get('/schools/autocomplete', { params });
      return response.data;
    } catch (error) {
      console.error('Failed to fetch schools:', error);
      throw error;
    }
  },
  /**
   * Paginated school list for management pages
   * Returns { data: School[], last_page: number, ... } from /schools endpoint
   */
  paginate: (params?: Record<string, any>) =>
    apiClient.get('/schools', { params }).then((r) => r.data),
  get: (id: number) => apiClient.get(`/schools/${id}`).then((r) => r.data),
  create: (data: any) => apiClient.post('/schools', data).then((r) => r.data),
  update: (id: number, data: any) => apiClient.put(`/schools/${id}`, data, { timeout: 60000 }).then((r) => r.data?.data ?? r.data),
  delete: (id: number) => apiClient.delete(`/schools/${id}`).then((r) => r.data),
  profile: () => apiClient.get('/schools/profile/me').then((r) => r.data),
  import: (schools: any[]) => apiClient.post('/schools/import', { schools }).then((r) => r.data),
  deleteAll: () => apiClient.delete('/schools/delete-all').then((r) => r.data),
  generateAccounts: (schoolId?: number) => apiClient.post('/schools/generate-accounts', schoolId ? { school_id: schoolId } : {}).then((r) => r.data),
  toggleSkSubmission: (schoolId: number, unlocked: boolean | null) =>
    apiClient.patch(`/schools/${schoolId}/sk-submission-unlock`, { sk_submission_unlocked: unlocked }).then((r) => r.data),
  resetAllSkSubmission: () =>
    apiClient.patch('/schools/sk-submission-reset-all').then((r) => r.data),
  getDataReadiness: (params?: {
    search?: string;
    kecamatan?: string;
    jenjang?: string;
    status?: string;
    page?: number;
    per_page?: number;
  }): Promise<SchoolReadinessResponse> =>
    apiClient.get('/schools/data-readiness', { params }).then((r) => r.data),
  updateManualStudents: (
    schoolId: number,
    count: number | null,
    perClass?: Record<string, number> | null
  ): Promise<{ success: boolean; message: string; data: any }> =>
    apiClient.patch(`/schools/${schoolId}/manual-students`, {
      jumlah_siswa_manual: count,
      jumlah_siswa_per_kelas: perClass,
    }).then((r) => r.data),
};


// ── SK Documents API ──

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
  }) =>
    apiClient.post('/sk-documents/bulk-request', data, { timeout: 180000 }).then((r) => r.data),
  batchUpdateStatus: (ids: number[], status: string, rejectionReason?: string) =>
    apiClient.patch('/sk-documents/batch-status', { ids, status, rejection_reason: rejectionReason }).then((r) => r.data),
  getRevisions: () => apiClient.get('/sk-documents-revisions').then((r) => r.data),
  countByStatus: (params?: Record<string, any>) =>
    apiClient.get('/sk-documents-count', { params }).then((r) => r.data),
  /**
   * Fetch next available nomor urut SK secara atomic dari backend.
   * Selalu dipanggil tepat sebelum Generate — bukan saat page mount.
   * Backend menggunakan PostgreSQL advisory lock untuk mencegah race condition.
   */
  reserveNomor: (year: number, count: number = 1): Promise<{ next_nomor: number; next_nomor_str: string; year: number }> =>
    apiClient.post('/sk-documents/reserve-nomor', { year, count }).then((r) => r.data),
};

// ── Users API ──

export const userApi = {
  list: (params?: Record<string, any>) => apiClient.get('/users', { params }).then((r) => r.data),
  get: (id: number) => apiClient.get(`/users/${id}`).then((r) => r.data),
  create: (data: Record<string, unknown>) => apiClient.post('/users', data).then((r) => r.data),
  update: (id: number, data: any) => apiClient.put(`/users/${id}`, data).then((r) => r.data),
  delete: (id: number) => apiClient.delete(`/users/${id}`).then((r) => r.data),
  forceDelete: (id: number) => apiClient.delete(`/users/${id}/force`).then((r) => r.data),
};

// ── Notifications API ──

export const notificationApi = {
  list: () => apiClient.get('/notifications').then((r) => r.data),
  unreadCount: () => apiClient.get('/notifications/unread-count').then((r) => r.data),
  markRead: (id: number) => apiClient.patch(`/notifications/${id}/read`).then((r) => r.data),
  markAllRead: () => apiClient.patch('/notifications/mark-all-read').then((r) => r.data),
};

// ── Settings API ──

export const settingApi = {
  list: () => apiClient.get('/settings').then((r) => r.data),
  get: (key: string) => apiClient.get(`/settings/${key}`).then((r) => r.data),
  /** update({ key, value }) OR update(key, value, schoolId) */
  update: (keyOrObj: string | { key: string; value: string; school_id?: number | null }, value?: string, schoolId?: number) => {
    const payload = typeof keyOrObj === 'object'
      ? keyOrObj
      : { key: keyOrObj, value: value ?? '', school_id: schoolId }
    return apiClient.post('/settings', payload).then((r) => r.data)
  },
};

// ── Media API ──

export const mediaApi = {
  upload: (file: File | FormData, folder: string = 'general') => {
    const formData = file instanceof FormData ? file : (() => {
      const fd = new FormData()
      fd.append('file', file)
      fd.append('folder', folder)
      return fd
    })()
    return apiClient.post('/files/upload', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
      timeout: 120000,
    }).then((r) => r.data)
  },
  delete: (path: string) => apiClient.delete('/files', { data: { path } }).then((r) => r.data),
};


// ── Attendance API ──

export const attendanceApi = {
  teacherIndex: (params?: Record<string, any>) => apiClient.get('/attendance/teacher', { params }).then((r) => r.data),
  teacherStore: (data: any) => apiClient.post('/attendance/teacher', data).then((r) => r.data),
  studentLogIndex: (params?: Record<string, any>) => apiClient.get('/attendance/student-log', { params }).then((r) => r.data),
  studentLogStore: (data: any) => apiClient.post('/attendance/student-log', data).then((r) => r.data),
  qrScan: (code: string, type: 'teacher' | 'student', latitude?: number, longitude?: number) => {
    const payload: any = { code, type };
    if (latitude !== undefined && longitude !== undefined) {
      payload.latitude = latitude;
      payload.longitude = longitude;
    }
    return apiClient.post('/attendance/qr-scan', payload).then((r) => r.data);
  },
  studentReport: (params?: Record<string, any>) => apiClient.get('/attendance/student-report', { params }).then((r) => r.data),
  settingsShow: () => apiClient.get('/attendance/settings').then((r) => r.data),
  settingsUpdate: (data: any) => apiClient.put('/attendance/settings', data).then((r) => r.data),
  checkWaConnection: () => apiClient.get('/attendance/check-wa').then((r) => r.data),
  
  // Master Attendance Data
  subjectList: () => apiClient.get('/attendance/subjects').then((r) => r.data),
  subjectStore: (data: any) => apiClient.post('/attendance/subjects', data).then((r) => r.data),
  subjectUpdate: (id: number, data: any) => apiClient.put(`/attendance/subjects/${id}`, data).then((r) => r.data),
  subjectDelete: (id: number) => apiClient.delete(`/attendance/subjects/${id}`).then((r) => r.data),
  
  classList: () => apiClient.get('/attendance/classes').then((r) => r.data),
  classStore: (data: any) => apiClient.post('/attendance/classes', data).then((r) => r.data),
  classUpdate: (id: number, data: any) => apiClient.put(`/attendance/classes/${id}`, data).then((r) => r.data),
  
  scheduleList: (params?: Record<string, any>) => apiClient.get('/attendance/schedules', { params }).then((r) => r.data),
  scheduleStore: (data: any) => apiClient.post('/attendance/schedules', data).then((r) => r.data),
  
  verifyPin: (pin: string) => apiClient.post('/attendance/verify-pin', { pin }).then((r) => r.data),
};

// ── Public Attendance API (no auth token — PIN protected) ──
// Used by standalone /scan page accessible by teachers without login

export const publicAttendanceApi = {
  schools: () =>
    axios.get(`${API_BASE_URL}/public/attendance/schools`).then((r) => r.data),

  verifyPin: (schoolId: number, pin: string) =>
    axios.post(`${API_BASE_URL}/public/attendance/verify-pin`, { school_id: schoolId, pin }).then((r) => r.data),

  classes: (schoolId: number) =>
    axios.get(`${API_BASE_URL}/public/attendance/classes`, { params: { school_id: schoolId } }).then((r) => r.data),

  subjects: (schoolId: number) =>
    axios.get(`${API_BASE_URL}/public/attendance/subjects`, { params: { school_id: schoolId } }).then((r) => r.data),

  schedules: (schoolId: number) =>
    axios.get(`${API_BASE_URL}/public/attendance/schedules`, { params: { school_id: schoolId } }).then((r) => r.data),

  students: (schoolId: number, classId: number) =>
    axios.get(`${API_BASE_URL}/public/attendance/students`, { params: { school_id: schoolId, class_id: classId } }).then((r) => r.data),

  studentLogShow: (schoolId: number, classId: number, subjectId: number, tanggal: string) =>
    axios.get(`${API_BASE_URL}/public/attendance/student-log`, {
      params: { school_id: schoolId, class_id: classId, subject_id: subjectId, tanggal },
    }).then((r) => r.data),

  studentLogStore: (data: {
    school_id: number;
    pin: string;
    class_id: number;
    subject_id: number;
    tanggal: string;
    jam_ke?: number;
    logs: Array<{ student_id: number; status: string }>;
  }) => axios.post(`${API_BASE_URL}/public/attendance/student-log`, data).then((r) => r.data),

  qrScan: (schoolId: number, pin: string, code: string, type: 'teacher' | 'student') =>
    axios.post(`${API_BASE_URL}/public/attendance/qr-scan`, { school_id: schoolId, pin, code, type }).then((r) => r.data),
};

export const headmasterApi = {
  list: (params?: Record<string, any>) => apiClient.get('/headmasters', { params }).then((r) => r.data),
  get: (id: number) => apiClient.get(`/headmasters/${id}`).then((r) => r.data),
  expiring: () => apiClient.get('/headmasters/expiring').then((r) => r.data),
  getNextNomor: () => apiClient.get<{ last_seq: number; last_nomor_sk: string | null; next_seq: number; next_seq_formatted: string }>('/headmasters/next-nomor').then((r) => r.data),
  create: (data: Record<string, any>) => apiClient.post('/headmasters', data).then((r) => r.data),
  approve: (id: number, data?: Record<string, any>) => apiClient.post(`/headmasters/${id}/approve`, data ?? {}).then((r) => r.data),
  reject: (id: number, data?: Record<string, any>) => apiClient.post(`/headmasters/${id}/reject`, data ?? {}).then((r) => r.data),
  update: (id: number, data: Record<string, any>) => apiClient.patch(`/headmasters/${id}`, data).then((r) => r.data),
  delete: (id: number) => apiClient.delete(`/headmasters/${id}`).then((r) => r.data),
};

// ── Verification API ──

export const verificationApi = {
  verifyByCode: (code: string) => apiClient.get(`/verify/sk/${code}`).then((r) => r.data),
  verifyByNim: (nim: string) => apiClient.get(`/verify/teacher/${nim}`).then((r) => r.data),
  verifyByNisn: (nisn: string) => apiClient.get(`/verify/student/${nisn}`).then((r) => r.data),
  verifyBySk: (nomor: string) => apiClient.get(`/verify/sk/${nomor}`),
};

// ── NUPTK Submissions API ──

export const nuptkApi = {
  list: (params?: Record<string, any>) => apiClient.get('/nuptk-submissions', { params }).then((r) => r.data),
  store: (data: any) => apiClient.post('/nuptk-submissions', data).then((r) => r.data),
  approve: (id: number, data: { nomor_surat_rekomendasi: string, tanggal_surat_rekomendasi: string }) =>
    apiClient.post(`/nuptk-submissions/${id}/approve`, data).then((r) => r.data),
  reject: (id: number, data: { rejection_reason: string }) =>
    apiClient.post(`/nuptk-submissions/${id}/reject`, data).then((r) => r.data),
};

// ── Mutations API ──

export const mutationApi = {
  list: (params?: Record<string, any>) => apiClient.get('/teacher-mutations', { params }).then((r) => r.data),
  move: (data: { teacher_id: number; to_school_id: number; sk_number: string; reason?: string; effective_date: string }) =>
    apiClient.post('/teacher-mutations', data).then((r) => r.data),
};

// ── Audit API ──

export const auditApi = {
  healthCheck: () => apiClient.post('/data-audit/health-check').then((r) => r.data), // [FIX P1-05] Backend route is POST
};

// ── Activity Logs API ──

export const activityLogApi = {
  list: (params?: Record<string, any>) => apiClient.get('/activity-logs', { params }).then((r) => r.data),
  export: (params?: Record<string, any>) => apiClient.get('/activity-logs/export', { params, responseType: 'blob' }).then((r) => r.data),
};

export const approvalApi = {
  getHistory: (documentId: string, documentType?: string) =>
    apiClient.get('/approval-history', { params: { document_id: documentId, document_type: documentType } }).then((r) => r.data),
};

export const eventApi = {
  list: (params?: Record<string, any>) => apiClient.get('/events', { params }).then((r) => r.data),
  get: (id: number) => apiClient.get(`/events/${id}`).then((r) => r.data),
  create: (data: any) => apiClient.post('/events', data).then((r) => r.data),
  update: (id: number, data: any) => apiClient.put(`/events/${id}`, data).then((r) => r.data),
  delete: (id: number) => apiClient.delete(`/events/${id}`).then((r) => r.data),
  tally: (eventId: number) => apiClient.get(`/events/${eventId}/tally`).then((r) => r.data),

  // Competitions
  competitions: {
    list: (eventId: number) => apiClient.get(`/events/${eventId}/competitions`).then((r) => r.data),
    get: (id: number) => apiClient.get(`/competitions/${id}`).then((r) => r.data),
    create: (eventId: number, data: any) => apiClient.post(`/events/${eventId}/competitions`, data).then((r) => r.data),
    update: (id: number, data: any) => apiClient.put(`/competitions/${id}`, data).then((r) => r.data),
    delete: (id: number) => apiClient.delete(`/competitions/${id}`).then((r) => r.data),
    /** Buat semua cabang lomba Harlah ke-97 sekaligus (idempotent) */
    seedHarlah97: (eventId: number) => apiClient.post(`/events/${eventId}/seed-harlah97`).then((r) => r.data),
    /** Tetapkan 3 besar finalis per jenjang untuk anugerah guru & madrasah berprestasi */
    promoteFinalists: (competitionId: number) => apiClient.post(`/competitions/${competitionId}/promote-finalists`).then((r) => r.data),
    /** Reset seluruh nilai juri dan peringkat untuk cabang lomba */
    resetScores: (competitionId: number) => apiClient.post(`/competitions/${competitionId}/reset-scores`).then((r) => r.data),
    /** Kunci nilai untuk satu cabang lomba */
    lockScores: (competitionId: number) => apiClient.post(`/competitions/${competitionId}/lock-scores`).then((r) => r.data),
    /** Buka kunci nilai untuk satu cabang lomba */
    unlockScores: (competitionId: number) => apiClient.post(`/competitions/${competitionId}/unlock-scores`).then((r) => r.data),
    /** Kunci semua nilai cabang lomba secara global */
    lockAllScores: () => apiClient.post(`/competitions/lock-all-scores`).then((r) => r.data),
    /** Buka kunci semua nilai cabang lomba secara global */
    unlockAllScores: () => apiClient.post(`/competitions/unlock-all-scores`).then((r) => r.data),
  },

  // Participants
  participants: {
    list: (competitionId: number) => apiClient.get(`/competitions/${competitionId}/participants`).then((r) => r.data),
    create: (competitionId: number, data: any) => apiClient.post(`/competitions/${competitionId}/participants`, data).then((r) => r.data),
    update: (id: number, data: any) => apiClient.put(`/participants/${id}`, data).then((r) => r.data),
    delete: (id: number) => apiClient.delete(`/participants/${id}`).then((r) => r.data),
  },

  // Results
  results: {
    save: (competitionId: number, data: any) => apiClient.post(`/competitions/${competitionId}/results`, data).then((r) => r.data),
    saveBulk: (competitionId: number, results: any[]) => apiClient.post(`/competitions/${competitionId}/results/bulk`, { results }).then((r) => r.data),
    import: (competitionId: number, file: File) => {
      const formData = new FormData();
      formData.append('file', file);
      return apiClient.post(`/competitions/${competitionId}/results/import`, formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      }).then((r) => r.data);
    },
  },

  // Anugerah Registrations
  anugerah: {
    list: (params?: Record<string, any>) => apiClient.get('/anugerah-registrations', { params }).then((r) => r.data),
    get: (id: number) => apiClient.get(`/anugerah-registrations/${id}`).then((r) => r.data),
    create: (data: any) => apiClient.post('/anugerah-registrations', data).then((r) => r.data),
    update: (id: number, data: any) => apiClient.put(`/anugerah-registrations/${id}`, data).then((r) => r.data),
    delete: (id: number) => apiClient.delete(`/anugerah-registrations/${id}`).then((r) => r.data),
    submit: (id: number) => apiClient.post(`/anugerah-registrations/${id}/submit`).then((r) => r.data),
    review: (id: number, data: any) => apiClient.post(`/anugerah-registrations/${id}/review`, data).then((r) => r.data),
    previewScore: (prestasiList: any[]) => apiClient.post('/anugerah-registrations/preview-score', { prestasi_list: prestasiList }).then((r) => r.data),
  },

  // Jury PIN management
  juryPin: {
    get: (competitionId: number) => apiClient.get(`/competitions/${competitionId}/jury-pin`).then((r) => r.data),
    set: (competitionId: number, pin: string) => apiClient.post(`/competitions/${competitionId}/jury-pin`, { pin }).then((r) => r.data),
  },

  // Legacy compat
  importCompetitionResults: (competitionId: string, file: File) => {
    const formData = new FormData();
    formData.append('file', file);
    return apiClient.post(`/competitions/${competitionId}/results/import`, formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then((r) => r.data);
  },
};

// ── Reports API ──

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
    apiClient.get('/reports/sk-belum-mengajukan/export', {
      params,
      responseType: 'blob',
    }).then((r) => r.data),
  blastSkBelumMengajukan: (params?: SkBelumMengajukanParams): Promise<any> =>
    apiClient.post('/reports/sk-belum-mengajukan/blast', params).then((r) => r.data),
};

// ── SK Templates API ──

export const skTemplateApi = {
  list: (params?: { sk_type?: string }) =>
    apiClient.get('/sk-templates', { params }).then((r) => r.data),

  upload: (file: File, skType: string) => {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('sk_type', skType);
    return apiClient.post('/sk-templates', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then((r) => r.data);
  },

  activate: (id: number) =>
    apiClient.post(`/sk-templates/${id}/activate`).then((r) => r.data),

  delete: (id: number) =>
    apiClient.delete(`/sk-templates/${id}`).then((r) => r.data),

  downloadUrl: (id: number) =>
    apiClient.get(`/sk-templates/${id}/download`, { responseType: 'blob' }).then((r) => r),

  downloadArrayBuffer: (id: number): Promise<ArrayBuffer> =>
    apiClient.get(`/sk-templates/${id}/download`, { responseType: 'arraybuffer' }).then((r) => r.data),

  /**
   * Returns the direct stream URL for a template file.
   * The endpoint streams the file directly — no redirect, no presigned URL.
   * Use this URL with window.open() or an <a> tag to trigger a download.
   * Note: Token is passed via Authorization header, not query parameter.
   */
  getDownloadStreamUrl: (id: number): string => {
    const base = (import.meta.env.VITE_API_URL || 'http://localhost:8000/api').replace(/\/$/, '')
    return `${base}/sk-templates/${id}/download`
  },

  getActive: (skType: string) =>
    apiClient.get('/sk-templates/active', { params: { sk_type: skType } }).then((r) => r.data),

  getActiveSuratPermohonan: () =>
    apiClient.get('/sk-templates/active', { params: { sk_type: 'surat_permohonan' } }).then((r) => r.data),
};
