/**
 * useMeetingAttendance Hook Tests
 * Tests for real-time polling hook
 */

import { describe, it, expect, vi, beforeEach } from 'vitest';
import { renderHook, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import React from 'react';
import { useMeetingAttendance } from '../useMeetingAttendance';
import { meetingService } from '../../services/meetingService';
import type { Meeting } from '../../types/meeting.types';

vi.mock('../../services/meetingService');

const mockGetById = vi.mocked(meetingService.getById);

const mockMeeting: Meeting = {
  id: 1,
  title: 'Rapat Koordinasi',
  agenda: null,
  location: 'Aula',
  started_at: '2025-02-15T08:00:00Z',
  ended_at: '2025-02-15T12:00:00Z',
  status: 'ongoing',
  geolocation_enabled: false,
  latitude: null,
  longitude: null,
  geolocation_radius_meters: null,
  qr_umum_url: 'https://example.com/qr-umum',
  qr_umum_token: null,
  schools: [],
  participants: [],
  attendance_stats: { total: 10, present: 4, absent: 6, delegation: 1, walk_in: 0, percentage: 40 },
  minutes: null,
  photos: [],
  invitation_blast_id: null,
  reminder_blast_id: null,
  reminder_scheduled_at: null,
  created_by: 1,
  created_by_name: 'Admin',
  created_at: '2025-02-01T00:00:00Z',
  updated_at: '2025-02-01T00:00:00Z',
};

function createWrapper() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return ({ children }: { children: React.ReactNode }) =>
    React.createElement(QueryClientProvider, { client: queryClient }, children);
}

describe('useMeetingAttendance', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('should fetch meeting data for attendance', async () => {
    mockGetById.mockResolvedValueOnce(mockMeeting);

    const { result } = renderHook(() => useMeetingAttendance(1), { wrapper: createWrapper() });

    await waitFor(() => expect(result.current.isSuccess).toBe(true));

    expect(result.current.data?.attendance_stats.total).toBe(10);
    expect(result.current.data?.attendance_stats.present).toBe(4);
    expect(mockGetById).toHaveBeenCalledWith(1);
  });

  it('should not fetch when meetingId is null', () => {
    const { result } = renderHook(() => useMeetingAttendance(null), { wrapper: createWrapper() });

    expect(result.current.isLoading).toBe(false);
    expect(mockGetById).not.toHaveBeenCalled();
  });

  it('should use meeting-attendance query key', async () => {
    mockGetById.mockResolvedValueOnce(mockMeeting);

    const queryClient = new QueryClient({
      defaultOptions: { queries: { retry: false } },
    });
    const wrapper = ({ children }: { children: React.ReactNode }) =>
      React.createElement(QueryClientProvider, { client: queryClient }, children);

    renderHook(() => useMeetingAttendance(1), { wrapper });

    await waitFor(() => {
      const cache = queryClient.getQueryCache().findAll({ queryKey: ['meeting-attendance', 1] });
      expect(cache.length).toBeGreaterThan(0);
    });
  });

  it('should set isError on failure', async () => {
    mockGetById.mockRejectedValueOnce(new Error('Server error'));

    const { result } = renderHook(() => useMeetingAttendance(1), { wrapper: createWrapper() });

    await waitFor(() => expect(result.current.isError).toBe(true));
  });
});
