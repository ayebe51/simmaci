import { apiClient } from './client';

export const eventApi = {
  list: (params?: Record<string, any>) => apiClient.get('/events', { params }).then((r) => r.data),
  get: (id: number) => apiClient.get(`/events/${id}`).then((r) => r.data),
  create: (data: any) => apiClient.post('/events', data).then((r) => r.data),
  update: (id: number, data: any) => apiClient.put(`/events/${id}`, data).then((r) => r.data),
  delete: (id: number) => apiClient.delete(`/events/${id}`).then((r) => r.data),
  tally: (eventId: number) => apiClient.get(`/events/${eventId}/tally`).then((r) => r.data),

  competitions: {
    list: (eventId: number) => apiClient.get(`/events/${eventId}/competitions`).then((r) => r.data),
    get: (id: number) => apiClient.get(`/competitions/${id}`).then((r) => r.data),
    create: (eventId: number, data: any) => apiClient.post(`/events/${eventId}/competitions`, data).then((r) => r.data),
    update: (id: number, data: any) => apiClient.put(`/competitions/${id}`, data).then((r) => r.data),
    delete: (id: number) => apiClient.delete(`/competitions/${id}`).then((r) => r.data),
    seedHarlah97: (eventId: number) => apiClient.post(`/events/${eventId}/seed-harlah97`).then((r) => r.data),
    promoteFinalists: (competitionId: number) =>
      apiClient.post(`/competitions/${competitionId}/promote-finalists`).then((r) => r.data),
    resetScores: (competitionId: number) => apiClient.post(`/competitions/${competitionId}/reset-scores`).then((r) => r.data),
    lockScores: (competitionId: number) => apiClient.post(`/competitions/${competitionId}/lock-scores`).then((r) => r.data),
    unlockScores: (competitionId: number) => apiClient.post(`/competitions/${competitionId}/unlock-scores`).then((r) => r.data),
    lockAllScores: () => apiClient.post('/competitions/lock-all-scores').then((r) => r.data),
    unlockAllScores: () => apiClient.post('/competitions/unlock-all-scores').then((r) => r.data),
  },

  participants: {
    list: (competitionId: number) => apiClient.get(`/competitions/${competitionId}/participants`).then((r) => r.data),
    create: (competitionId: number, data: any) =>
      apiClient.post(`/competitions/${competitionId}/participants`, data).then((r) => r.data),
    update: (id: number, data: any) => apiClient.put(`/participants/${id}`, data).then((r) => r.data),
    delete: (id: number) => apiClient.delete(`/participants/${id}`).then((r) => r.data),
  },

  results: {
    save: (competitionId: number, data: any) => apiClient.post(`/competitions/${competitionId}/results`, data).then((r) => r.data),
    saveBulk: (competitionId: number, results: any[]) =>
      apiClient.post(`/competitions/${competitionId}/results/bulk`, { results }).then((r) => r.data),
    import: (competitionId: number, file: File) => {
      const formData = new FormData();
      formData.append('file', file);
      return apiClient
        .post(`/competitions/${competitionId}/results/import`, formData, {
          headers: { 'Content-Type': 'multipart/form-data' },
        })
        .then((r) => r.data);
    },
  },

  anugerah: {
    list: (params?: Record<string, any>) => apiClient.get('/anugerah-registrations', { params }).then((r) => r.data),
    get: (id: number) => apiClient.get(`/anugerah-registrations/${id}`).then((r) => r.data),
    create: (data: any) => apiClient.post('/anugerah-registrations', data).then((r) => r.data),
    update: (id: number, data: any) => apiClient.put(`/anugerah-registrations/${id}`, data).then((r) => r.data),
    delete: (id: number) => apiClient.delete(`/anugerah-registrations/${id}`).then((r) => r.data),
    submit: (id: number) => apiClient.post(`/anugerah-registrations/${id}/submit`).then((r) => r.data),
    review: (id: number, data: any) => apiClient.post(`/anugerah-registrations/${id}/review`, data).then((r) => r.data),
    previewScore: (prestasiList: any[]) =>
      apiClient.post('/anugerah-registrations/preview-score', { prestasi_list: prestasiList }).then((r) => r.data),
  },

  juryPin: {
    get: (competitionId: number) => apiClient.get(`/competitions/${competitionId}/jury-pin`).then((r) => r.data),
    set: (competitionId: number, pin: string) => apiClient.post(`/competitions/${competitionId}/jury-pin`, { pin }).then((r) => r.data),
  },

  importCompetitionResults: (competitionId: string, file: File) => {
    const formData = new FormData();
    formData.append('file', file);
    return apiClient
      .post(`/competitions/${competitionId}/results/import`, formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      })
      .then((r) => r.data);
  },
};
