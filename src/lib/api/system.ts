import { apiClient } from './client';

export const notificationApi = {
  list: () => apiClient.get('/notifications').then((r) => r.data),
  unreadCount: () => apiClient.get('/notifications/unread-count').then((r) => r.data),
  markRead: (id: number) => apiClient.patch(`/notifications/${id}/read`).then((r) => r.data),
  markAllRead: () => apiClient.patch('/notifications/mark-all-read').then((r) => r.data),
};

export const settingApi = {
  list: () => apiClient.get('/settings').then((r) => r.data),
  get: (key: string) => apiClient.get(`/settings/${key}`).then((r) => r.data),
  update: (keyOrObj: string | { key: string; value: string; school_id?: number | null }, value?: string, schoolId?: number) => {
    const payload =
      typeof keyOrObj === 'object' ? keyOrObj : { key: keyOrObj, value: value ?? '', school_id: schoolId };
    return apiClient.post('/settings', payload).then((r) => r.data);
  },
};

export const mediaApi = {
  upload: (file: File | FormData, folder: string = 'general') => {
    const formData =
      file instanceof FormData
        ? file
        : (() => {
            const fd = new FormData();
            fd.append('file', file);
            fd.append('folder', folder);
            return fd;
          })();
    return apiClient
      .post('/files/upload', formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
        timeout: 120000,
      })
      .then((r) => r.data);
  },
  delete: (path: string) => apiClient.delete('/files', { data: { path } }).then((r) => r.data),
};

export const auditApi = {
  healthCheck: () => apiClient.post('/data-audit/health-check').then((r) => r.data),
};

export const activityLogApi = {
  list: (params?: Record<string, any>) => apiClient.get('/activity-logs', { params }).then((r) => r.data),
  export: (params?: Record<string, any>) =>
    apiClient.get('/activity-logs/export', { params, responseType: 'blob' }).then((r) => r.data),
};
