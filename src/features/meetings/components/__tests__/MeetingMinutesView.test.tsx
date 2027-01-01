import React from 'react';
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MeetingMinutesView } from '../MeetingMinutesView';
import { meetingMinutesService } from '../../services/meetingMinutesService';
import type { MeetingMinutes } from '../../types/meeting.types';

vi.mock('../../services/meetingMinutesService', () => ({
  meetingMinutesService: {
    exportPdf: vi.fn(),
    exportDocx: vi.fn(),
  },
}));

vi.mock('sonner', () => ({
  toast: {
    success: vi.fn(),
    error: vi.fn(),
  },
}));

const mockMinutesService = vi.mocked(meetingMinutesService);

function renderWithQueryClient(ui: React.ReactElement) {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>{ui}</QueryClientProvider>
  );
}

/**
 * MeetingMinutesView Component Tests
 *
 * Tests for the read-only minutes view component.
 * **Validates: Requirements 33**
 */
describe('MeetingMinutesView', () => {
  const mockMinutes: MeetingMinutes = {
    id: 1,
    meeting_id: 1,
    content: '<h2>Hasil Rapat</h2><p>Pembahasan program semester genap</p><ul><li>Item 1</li><li>Item 2</li></ul>',
    created_by: 1,
    created_by_name: 'Admin User',
    updated_by: null,
    updated_by_name: null,
    created_at: '2025-02-15T10:00:00Z',
    updated_at: '2025-02-15T10:00:00Z',
  };

  beforeEach(() => {
    vi.clearAllMocks();
    window.URL.createObjectURL = vi.fn(() => 'blob:mock-url');
    window.URL.revokeObjectURL = vi.fn();
  });

  describe('Rendering', () => {
    it('should render minutes content', () => {
      renderWithQueryClient(
        <MeetingMinutesView minutes={mockMinutes} isLoading={false} />
      );

      expect(screen.getByText('Hasil Rapat')).toBeInTheDocument();
      expect(screen.getByText('Pembahasan program semester genap')).toBeInTheDocument();
    });

    it('should render creator information', () => {
      renderWithQueryClient(
        <MeetingMinutesView minutes={mockMinutes} isLoading={false} />
      );

      expect(screen.getByText(/Dibuat oleh/i)).toBeInTheDocument();
      expect(screen.getByText('Admin User')).toBeInTheDocument();
      expect(screen.getByText(/15 Februari 2025/i)).toBeInTheDocument();
    });

    it('should render loading state', () => {
      renderWithQueryClient(
        <MeetingMinutesView minutes={null} isLoading={true} />
      );

      expect(screen.getByText(/Memuat notulensi/i)).toBeInTheDocument();
    });

    it('should render empty state when no minutes', () => {
      renderWithQueryClient(
        <MeetingMinutesView minutes={null} isLoading={false} />
      );

      expect(screen.getByText(/Belum ada notulensi untuk rapat ini/i)).toBeInTheDocument();
    });
  });

  describe('Content Rendering', () => {
    it('should render HTML content safely', () => {
      const minutesWithHTML: MeetingMinutes = {
        ...mockMinutes,
        content: '<h2>Heading</h2><p>Paragraph with <strong>bold</strong> text</p>',
      };

      renderWithQueryClient(
        <MeetingMinutesView minutes={minutesWithHTML} isLoading={false} />
      );

      expect(screen.getByText('Heading')).toBeInTheDocument();
      expect(screen.getByText(/Paragraph with/)).toBeInTheDocument();
      expect(screen.getByText('bold')).toBeInTheDocument();
    });

    it('should render lists correctly', () => {
      const minutesWithLists: MeetingMinutes = {
        ...mockMinutes,
        content: '<ul><li>Item 1</li><li>Item 2</li></ul><ol><li>First</li><li>Second</li></ol>',
      };

      renderWithQueryClient(
        <MeetingMinutesView minutes={minutesWithLists} isLoading={false} />
      );

      expect(screen.getByText('Item 1')).toBeInTheDocument();
      expect(screen.getByText('Item 2')).toBeInTheDocument();
      expect(screen.getByText('First')).toBeInTheDocument();
      expect(screen.getByText('Second')).toBeInTheDocument();
    });

    it('should render links correctly', () => {
      const minutesWithLinks: MeetingMinutes = {
        ...mockMinutes,
        content: '<p>Visit <a href="https://example.com">our website</a></p>',
      };

      renderWithQueryClient(
        <MeetingMinutesView minutes={minutesWithLinks} isLoading={false} />
      );

      const link = screen.getByRole('link', { name: /our website/i });
      expect(link).toHaveAttribute('href', 'https://example.com');
    });

    it('should render content inside prose container', () => {
      renderWithQueryClient(
        <MeetingMinutesView minutes={mockMinutes} isLoading={false} />
      );

      const content = screen.getByText('Pembahasan program semester genap');
      expect(content.closest('.prose')).toBeInTheDocument();
    });
  });

  describe('Metadata Display', () => {
    it('should display update information when updated_by_name is available', () => {
      const updatedMinutes: MeetingMinutes = {
        ...mockMinutes,
        updated_by: 2,
        updated_by_name: 'Editor User',
        updated_at: '2025-02-15T15:00:00Z',
      };

      renderWithQueryClient(
        <MeetingMinutesView minutes={updatedMinutes} isLoading={false} />
      );

      expect(screen.getByText(/Diperbarui oleh/i)).toBeInTheDocument();
      expect(screen.getByText('Editor User')).toBeInTheDocument();
    });

    it('should not display update information when updated_by_name is null', () => {
      renderWithQueryClient(
        <MeetingMinutesView minutes={mockMinutes} isLoading={false} />
      );

      expect(screen.queryByText(/Diperbarui oleh/i)).not.toBeInTheDocument();
    });
  });

  describe('Export Functionality', () => {
    it('should render PDF and DOCX export buttons', () => {
      renderWithQueryClient(
        <MeetingMinutesView minutes={mockMinutes} isLoading={false} />
      );

      expect(screen.getByRole('button', { name: /PDF/i })).toBeInTheDocument();
      expect(screen.getByRole('button', { name: /DOCX/i })).toBeInTheDocument();
    });

    it('should trigger PDF export when PDF button is clicked', async () => {
      const user = userEvent.setup();
      mockMinutesService.exportPdf.mockResolvedValueOnce(
        new Blob(['pdf'], { type: 'application/pdf' })
      );

      renderWithQueryClient(
        <MeetingMinutesView minutes={mockMinutes} isLoading={false} />
      );

      await user.click(screen.getByRole('button', { name: /PDF/i }));

      await waitFor(() => {
        expect(mockMinutesService.exportPdf).toHaveBeenCalledWith(1);
      });
    });

    it('should trigger DOCX export when DOCX button is clicked', async () => {
      const user = userEvent.setup();
      mockMinutesService.exportDocx.mockResolvedValueOnce(
        new Blob(['docx'], {
          type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        })
      );

      renderWithQueryClient(
        <MeetingMinutesView minutes={mockMinutes} isLoading={false} />
      );

      await user.click(screen.getByRole('button', { name: /DOCX/i }));

      await waitFor(() => {
        expect(mockMinutesService.exportDocx).toHaveBeenCalledWith(1);
      });
    });
  });
});
