/**
 * Meeting Service
 * Handles all API calls for meeting management, attendance, and reports
 */

import { apiClient } from '@/lib/api';
import {
  Meeting,
  CreateMeetingPayload,
  UpdateMeetingPayload,
  MeetingListParams,
  PaginatedResponse,
} from '../types/meeting.types';

export const meetingService = {
  // ── List & Detail ──

  list: async (params?: MeetingListParams): Promise<PaginatedResponse<Meeting>> => {
    const response = await apiClient.get('/meetings', { params });
    // apiClient interceptor unwraps { success, message, data: { items, meta } } → data = { items, meta }
    const d = response.data;
    if (d && d.items !== undefined) {
      const currentPage = d.meta?.currentPage ?? 1;
      const perPage = d.meta?.perPage ?? 20;
      const total = d.meta?.total ?? 0;
      const from = d.meta?.from ?? (d.items.length > 0 ? (currentPage - 1) * perPage + 1 : 0);
      const to = d.meta?.to ?? (d.items.length > 0 ? from + d.items.length - 1 : 0);
      return {
        data: d.items,
        current_page: currentPage,
        last_page: d.meta?.lastPage ?? 1,
        per_page: perPage,
        total,
        from,
        to,
      };
    }
    return d;
  },

  getById: async (id: number): Promise<Meeting> => {
    const response = await apiClient.get(`/meetings/${id}`);
    // Backend show() returns { meeting, attendance_stats }
    // apiClient interceptor unwraps outer { success, message, data } → data = { meeting, attendance_stats }
    const d = response.data;
    if (d && d.meeting) {
      return {
        ...d.meeting,
        attendance_stats: d.attendance_stats ?? d.meeting.attendance_stats,
      };
    }
    return d;
  },

  // ── CRUD ──

  create: async (payload: CreateMeetingPayload): Promise<Meeting> => {
    const response = await apiClient.post('/meetings', payload);
    return response.data.data ?? response.data;
  },

  update: async (id: number, payload: Partial<UpdateMeetingPayload>): Promise<Meeting> => {
    const response = await apiClient.put(`/meetings/${id}`, payload);
    return response.data.data ?? response.data;
  },

  delete: async (id: number): Promise<void> => {
    await apiClient.delete(`/meetings/${id}`);
  },

  // ── Participant Actions ──

  manualCheckIn: async (meetingId: number, participantId: number): Promise<void> => {
    await apiClient.post(`/meetings/${meetingId}/participants/${participantId}/check-in`);
  },

  resetCheckIn: async (meetingId: number, participantId: number): Promise<void> => {
    await apiClient.post(`/meetings/${meetingId}/participants/${participantId}/reset-check-in`);
  },

  deleteAttendance: async (meetingId: number, attendanceId: number): Promise<void> => {
    await apiClient.delete(`/meetings/${meetingId}/attendances/${attendanceId}`);
  },

  regenerateQr: async (meetingId: number, participantId: number): Promise<void> => {
    await apiClient.post(`/meetings/${meetingId}/participants/${participantId}/regenerate-qr`);
  },

  resendWa: async (meetingId: number, participantId: number, phoneNumber?: string): Promise<void> => {
    await apiClient.post(`/meetings/${meetingId}/participants/${participantId}/resend-wa`, {
      ...(phoneNumber ? { phone_number: phoneNumber } : {}),
    });
  },

  // ── Reports ──

  downloadPdf: async (meetingId: number): Promise<Blob> => {
    const response = await apiClient.get(`/meetings/${meetingId}/report/pdf`, {
      responseType: 'blob',
      headers: { Accept: 'application/pdf' },
    });
    return response.data;
  },

  downloadExcel: async (meetingId: number): Promise<Blob> => {
    const response = await apiClient.get(`/meetings/${meetingId}/report/excel`, {
      responseType: 'blob',
      headers: { Accept: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' },
    });
    return response.data;
  },

  // ── File URL helpers ──

  getFileUrl: (path: string): string => {
    const base = (import.meta.env.VITE_API_URL || 'http://localhost:8000/api').replace('/api', '');
    return `${base}/storage/${path}`;
  },
};
