import axios, { AxiosInstance, InternalAxiosRequestConfig } from 'axios';

/**
 * Central API client for SIM Maarif — replaces all Convex hooks with REST API calls.
 */

export const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000/api';
export const API_BASE_URL = API_URL;
export const API_STORAGE_URL = API_BASE_URL.replace('/api', '/storage');

export const getFileUrl = (path: string) => {
  if (!path) return '';
  if (path.startsWith('http')) return path;
  const cleanPath = path.startsWith('/') ? path.substring(1) : path;
  return `${API_BASE_URL.replace('/api', '')}/${cleanPath}`;
};

export const TOKEN_KEY = 'auth_token';
export const USER_KEY = 'user_data';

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
    if (method !== 'GET' && !config.url?.includes('/auth/')) {
      return Promise.reject({
        isMaintenance: true,
        message:
          'PEMBERITAHUAN: Sistem SIMMACI dinonaktifkan sementara untuk Mitigasi Darurat Serangan Siber Global (Zero-Day CVE-2026-109618 - NSA Alert). Tim Teknis sedang melakukan patching keamanan tingkat tinggi.',
      });
    }
  }

  return config;
});

// ── Response Interceptor: Handle 401 & Auto-Retry for GET Requests ──
const MAX_GET_RETRIES = 2;

apiClient.interceptors.response.use(
  (response) => {
    if (response.config.responseType === 'blob' || response.config.responseType === 'arraybuffer') {
      return response;
    }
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
        toast.error('⚠️ MAINTENANCE: ' + error.message, { id: 'maintenance', duration: 4000 });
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
