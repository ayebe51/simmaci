import axios from 'axios';
import { API_BASE_URL, apiClient } from './client';

export const staffAttendanceApi = {
  list: (params?: Record<string, any>) => apiClient.get('/staff-attendances', { params }).then((r) => r.data),
  manualRecord: (data: any) => apiClient.post('/staff-attendances/manual', data).then((r) => r.data),
  scan: (data: { qr_code: string; latitude: number; longitude: number; photo?: string; jenis_absen?: string; keterangan?: string }) =>
    apiClient.post('/public/attendance/staff-scan', data).then((r) => r.data),
  checkQr: (data: { qr_code: string }) => apiClient.post('/public/attendance/staff-check-qr', data).then((r) => r.data),
  getSettings: () => apiClient.get('/public/attendance/staff-settings').then((r) => r.data),
};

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

export const publicAttendanceApi = {
  schools: () => axios.get(`${API_BASE_URL}/public/attendance/schools`).then((r) => r.data),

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
    axios
      .get(`${API_BASE_URL}/public/attendance/student-log`, {
        params: { school_id: schoolId, class_id: classId, subject_id: subjectId, tanggal },
      })
      .then((r) => r.data),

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
