import React from 'react';
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MeetingPhotoGallery } from '../MeetingPhotoGallery';
import { meetingPhotoService } from '../../services/meetingPhotoService';
import type { MeetingPhoto } from '../../types/meeting.types';

vi.mock('yet-another-react-lightbox', () => ({
  default: ({
    open,
    close,
    slides,
    index,
  }: {
    open: boolean;
    close: () => void;
    slides: Array<{ src: string; title?: string }>;
    index: number;
  }) =>
    open ? (
      <div role="dialog" aria-label="Lightbox">
        <img src={slides[index]?.src} alt={slides[index]?.title || 'Lightbox image'} />
        <button type="button" onClick={close}>
          Close
        </button>
      </div>
    ) : null,
}));

vi.mock('../../services/meetingPhotoService', () => ({
  meetingPhotoService: {
    getFileUrl: vi.fn((path: string) => `https://example.com/storage/${path}`),
    getThumbnailUrl: vi.fn((path: string | null) =>
      path ? `https://example.com/storage/${path}` : null
    ),
    delete: vi.fn(),
    downloadAsZip: vi.fn(),
  },
}));

vi.mock('sonner', () => ({
  toast: {
    success: vi.fn(),
    error: vi.fn(),
  },
}));

const mockPhotoService = vi.mocked(meetingPhotoService);

function renderWithQueryClient(ui: React.ReactElement) {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>{ui}</QueryClientProvider>
  );
}

/**
 * MeetingPhotoGallery Component Tests
 *
 * Tests for the photo gallery component that displays meeting photos.
 * **Validates: Requirements 34**
 */
describe('MeetingPhotoGallery', () => {
  const mockPhotos: MeetingPhoto[] = [
    {
      id: 1,
      meeting_id: 10,
      file_path: 'meetings/10/photo1.jpg',
      thumbnail_path: 'meetings/10/thumb1.jpg',
      caption: 'Foto Pembukaan',
      uploaded_by: 1,
      uploaded_by_name: 'Admin User',
      created_at: '2025-02-15T10:00:00Z',
      updated_at: '2025-02-15T10:00:00Z',
    },
    {
      id: 2,
      meeting_id: 10,
      file_path: 'meetings/10/photo2.jpg',
      thumbnail_path: null,
      caption: null,
      uploaded_by: 1,
      uploaded_by_name: 'Admin User',
      created_at: '2025-02-15T11:00:00Z',
      updated_at: '2025-02-15T11:00:00Z',
    },
  ];

  beforeEach(() => {
    vi.clearAllMocks();
    window.URL.createObjectURL = vi.fn(() => 'blob:mock-zip');
    window.URL.revokeObjectURL = vi.fn();
  });

  describe('Rendering', () => {
    it('should render gallery with photos and alt texts', () => {
      renderWithQueryClient(
        <MeetingPhotoGallery photos={mockPhotos} meetingId={10} isLoading={false} />
      );

      expect(screen.getByAltText('Foto Pembukaan')).toBeInTheDocument();
      expect(screen.getByAltText('Foto 2')).toBeInTheDocument();
      expect(screen.getByText('Foto Pembukaan')).toBeInTheDocument();
    });

    it('should render empty state when no photos', () => {
      renderWithQueryClient(
        <MeetingPhotoGallery photos={[]} meetingId={10} isLoading={false} />
      );

      expect(screen.getByText(/Belum ada foto untuk rapat ini/i)).toBeInTheDocument();
    });

    it('should render loading state', () => {
      renderWithQueryClient(
        <MeetingPhotoGallery photos={[]} meetingId={10} isLoading={true} />
      );

      expect(screen.getByText(/Memuat foto/i)).toBeInTheDocument();
    });

    it('should display total photo count and download all button', () => {
      renderWithQueryClient(
        <MeetingPhotoGallery photos={mockPhotos} meetingId={10} isLoading={false} />
      );

      expect(screen.getByText(/Total foto:/i)).toBeInTheDocument();
      expect(screen.getByText('2')).toBeInTheDocument();
      expect(screen.getByRole('button', { name: /Unduh Semua/i })).toBeInTheDocument();
    });
  });

  describe('Download & Lightbox', () => {
    it('should call downloadAsZip when Unduh Semua is clicked', async () => {
      const user = userEvent.setup();
      mockPhotoService.downloadAsZip.mockResolvedValueOnce(
        new Blob(['zip'], { type: 'application/zip' })
      );

      renderWithQueryClient(
        <MeetingPhotoGallery photos={mockPhotos} meetingId={10} isLoading={false} />
      );

      await user.click(screen.getByRole('button', { name: /Unduh Semua/i }));

      await waitFor(() => {
        expect(mockPhotoService.downloadAsZip).toHaveBeenCalledWith(10);
      });
    });

    it('should open and close lightbox when photo is clicked', async () => {
      const user = userEvent.setup();
      renderWithQueryClient(
        <MeetingPhotoGallery photos={mockPhotos} meetingId={10} isLoading={false} />
      );

      await user.click(screen.getByAltText('Foto Pembukaan'));

      await waitFor(() => {
        expect(screen.getByRole('dialog')).toBeInTheDocument();
      });

      await user.click(screen.getByRole('button', { name: /Close/i }));

      await waitFor(() => {
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
      });
    });
  });

  describe('Delete Functionality', () => {
    it('should hide delete buttons when canDelete is false', () => {
      renderWithQueryClient(
        <MeetingPhotoGallery
          photos={mockPhotos}
          meetingId={10}
          isLoading={false}
          canDelete={false}
        />
      );

      // Only the "Unduh Semua" button should be rendered
      expect(screen.getAllByRole('button')).toHaveLength(1);
    });

    it('should show confirmation dialog and call delete when confirmed', async () => {
      const user = userEvent.setup();
      mockPhotoService.delete.mockResolvedValueOnce(undefined);

      renderWithQueryClient(
        <MeetingPhotoGallery
          photos={mockPhotos}
          meetingId={10}
          isLoading={false}
          canDelete={true}
        />
      );

      const buttons = screen.getAllByRole('button');
      // buttons[0] is "Unduh Semua"; buttons[1] is the first photo's delete trigger
      await user.click(buttons[1]);

      await waitFor(() => {
        expect(screen.getByText('Hapus Foto')).toBeInTheDocument();
      });

      await user.click(screen.getByRole('button', { name: /^Hapus$/i }));

      await waitFor(() => {
        expect(mockPhotoService.delete).toHaveBeenCalledWith(10, 1);
      });
    });

    it('should cancel deletion when Batal is clicked', async () => {
      const user = userEvent.setup();

      renderWithQueryClient(
        <MeetingPhotoGallery
          photos={mockPhotos}
          meetingId={10}
          isLoading={false}
          canDelete={true}
        />
      );

      const buttons = screen.getAllByRole('button');
      await user.click(buttons[1]);

      await waitFor(() => {
        expect(screen.getByText('Hapus Foto')).toBeInTheDocument();
      });

      await user.click(screen.getByRole('button', { name: /Batal/i }));

      expect(mockPhotoService.delete).not.toHaveBeenCalled();
    });
  });
});
