import { apiClient, TOKEN_KEY, USER_KEY } from './client';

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
    const { data } = await apiClient.get('/auth/me');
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

export const userApi = {
  list: (params?: Record<string, any>) => apiClient.get('/users', { params }).then((r) => r.data),
  get: (id: number) => apiClient.get(`/users/${id}`).then((r) => r.data),
  create: (data: Record<string, unknown>) => apiClient.post('/users', data).then((r) => r.data),
  update: (id: number, data: any) => apiClient.put(`/users/${id}`, data).then((r) => r.data),
  delete: (id: number) => apiClient.delete(`/users/${id}`).then((r) => r.data),
  forceDelete: (id: number) => apiClient.delete(`/users/${id}/force`).then((r) => r.data),
};
