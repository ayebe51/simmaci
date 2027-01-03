import React from 'react';
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MeetingPhotoUploader } from '../MeetingPhotoUploader';
import { meetingPhotoService } from '../../services/meetingPhotoService';
import { toast } from 'sonner';

vi.mock('../../services/meetingPhotoService', () => ({
  meetingPhotoService: {
    upload: vi.fn(),
  },
}));

vi.mock('sonner', () => ({
  toast: {
    success: vi.fn(),
    error: vi.fn(),
  },
}));

const mockPhotoService = vi.mocked(meetingPhotoService);
const mockToast = vi.mocked(toast);

function renderWithQueryClient(ui: React.ReactElement) {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>{ui}</QueryClientProvider>
  );
}

/**
 * MeetingPhotoUploader Component Tests
 *
 * Tests for the photo upload component used to upload meeting photos.
 * **Validates: Requirements 34**
 */
describe('MeetingPhotoUploader', () => {
  const mockOnUploadComplete = vi.fn();

  beforeEach(() => {
    vi.clearAllMocks();
    window.URL.createObjectURL = vi.fn(() => 'blob:preview-url');
    window.URL.revokeObjectURL = vi.fn();
  });

  describe('Rendering', () => {
    it('should render upload drop zone and file input', () => {
      const { container } = renderWithQueryClient(
        <MeetingPhotoUploader meetingId={5} onUploadComplete={mockOnUploadComplete} />
      );

      expect(screen.getByText(/Seret foto ke sini atau klik untuk memilih/i)).toBeInTheDocument();
      expect(screen.getByText(/Pilih Foto/i)).toBeInTheDocument();
      expect(container.querySelector('input[type="file"]')).toBeInTheDocument();
    });
  });

  describe('File Selection', () => {
    it('should display selected single image file', async () => {
      const user = userEvent.setup();
      const { container } = renderWithQueryClient(
        <MeetingPhotoUploader meetingId={5} onUploadComplete={mockOnUploadComplete} />
      );

      const fileInput = container.querySelector('input[type="file"]') as HTMLInputElement;
      const file = new File(['photo'], 'photo.jpg', { type: 'image/jpeg' });
      await user.upload(fileInput, file);

      await waitFor(() => {
        expect(screen.getByText('photo.jpg')).toBeInTheDocument();
        expect(screen.getByText(/1 foto dipilih/i)).toBeInTheDocument();
      });
    });

    it('should allow multiple file selection', async () => {
      const user = userEvent.setup();
      const { container } = renderWithQueryClient(
        <MeetingPhotoUploader meetingId={5} onUploadComplete={mockOnUploadComplete} />
      );

      const fileInput = container.querySelector('input[type="file"]') as HTMLInputElement;
      const files = [
        new File(['photo1'], 'photo1.jpg', { type: 'image/jpeg' }),
        new File(['photo2'], 'photo2.png', { type: 'image/png' }),
      ];
      await user.upload(fileInput, files);

      await waitFor(() => {
        expect(screen.getByText('photo1.jpg')).toBeInTheDocument();
        expect(screen.getByText('photo2.png')).toBeInTheDocument();
        expect(screen.getByText(/2 foto dipilih/i)).toBeInTheDocument();
      });
    });
  });

  describe('Drag and Drop', () => {
    it('should highlight drop zone on dragOver and reset on dragLeave', () => {
      renderWithQueryClient(
        <MeetingPhotoUploader meetingId={5} onUploadComplete={mockOnUploadComplete} />
      );

      const dropZone = screen
        .getByText(/Seret foto ke sini atau klik untuk memilih/i)
        .closest('div') as HTMLElement;

      fireEvent.dragOver(dropZone);
      expect(dropZone.className).toContain('border-blue-500');

      fireEvent.dragLeave(dropZone);
      expect(dropZone.className).not.toContain('border-blue-500');
    });

    it('should accept dropped image files', async () => {
      renderWithQueryClient(
        <MeetingPhotoUploader meetingId={5} onUploadComplete={mockOnUploadComplete} />
      );

      const dropZone = screen
        .getByText(/Seret foto ke sini atau klik untuk memilih/i)
        .closest('div') as HTMLElement;

      const file = new File(['photo'], 'dropped.jpg', { type: 'image/jpeg' });
      fireEvent.drop(dropZone, {
        dataTransfer: { files: [file] },
      });

      await waitFor(() => {
        expect(screen.getByText('dropped.jpg')).toBeInTheDocument();
      });
    });

    it('should reject dropped non-image files with error toast', () => {
      renderWithQueryClient(
        <MeetingPhotoUploader meetingId={5} onUploadComplete={mockOnUploadComplete} />
      );

      const dropZone = screen
        .getByText(/Seret foto ke sini atau klik untuk memilih/i)
        .closest('div') as HTMLElement;

      const pdfFile = new File(['pdf'], 'doc.pdf', { type: 'application/pdf' });
      fireEvent.drop(dropZone, {
        dataTransfer: { files: [pdfFile] },
      });

      expect(mockToast.error).toHaveBeenCalledWith('Hanya file gambar yang diperbolehkan');
    });
  });

  describe('File Validation', () => {
    it('should reject non-image files selected via input', () => {
      const { container } = renderWithQueryClient(
        <MeetingPhotoUploader meetingId={5} onUploadComplete={mockOnUploadComplete} />
      );

      const fileInput = container.querySelector('input[type="file"]') as HTMLInputElement;
      const pdfFile = new File(['document'], 'document.pdf', { type: 'application/pdf' });
      fireEvent.change(fileInput, { target: { files: [pdfFile] } });

      expect(mockToast.error).toHaveBeenCalledWith('document.pdf bukan file gambar');
      expect(screen.queryByText('document.pdf')).not.toBeInTheDocument();
    });

    it('should reject files larger than 10MB', () => {
      const { container } = renderWithQueryClient(
        <MeetingPhotoUploader meetingId={5} onUploadComplete={mockOnUploadComplete} />
      );

      const fileInput = container.querySelector('input[type="file"]') as HTMLInputElement;
      const largeFile = new File(['x'], 'large.jpg', { type: 'image/jpeg' });
      Object.defineProperty(largeFile, 'size', { value: 11 * 1024 * 1024 });

      fireEvent.change(fileInput, { target: { files: [largeFile] } });

      expect(mockToast.error).toHaveBeenCalledWith('large.jpg terlalu besar (max 10MB)');
      expect(screen.queryByText('large.jpg')).not.toBeInTheDocument();
    });
  });

  describe('Upload & Remove Functionality', () => {
    it('should upload files with captions, clear list, and invoke onUploadComplete', async () => {
      const user = userEvent.setup();
      mockPhotoService.upload.mockResolvedValueOnce([
        {
          id: 99,
          meeting_id: 5,
          file_path: 'meetings/5/photo.jpg',
          thumbnail_path: null,
          caption: 'Sesi Pembukaan',
          uploaded_by: 1,
          uploaded_by_name: 'Admin',
          created_at: '2025-02-15T10:00:00Z',
          updated_at: '2025-02-15T10:00:00Z',
        },
      ]);

      const { container } = renderWithQueryClient(
        <MeetingPhotoUploader meetingId={5} onUploadComplete={mockOnUploadComplete} />
      );

      const fileInput = container.querySelector('input[type="file"]') as HTMLInputElement;
      const file = new File(['photo'], 'photo.jpg', { type: 'image/jpeg' });
      await user.upload(fileInput, file);

      const captionInput = screen.getByPlaceholderText(/Tambahkan keterangan/i);
      await user.type(captionInput, 'Sesi Pembukaan');

      await user.click(screen.getByRole('button', { name: /Unggah 1 Foto/i }));

      await waitFor(() => {
        expect(mockPhotoService.upload).toHaveBeenCalledWith(5, [file], ['Sesi Pembukaan']);
        expect(mockOnUploadComplete).toHaveBeenCalled();
        expect(screen.queryByText('photo.jpg')).not.toBeInTheDocument();
      });
    });

    it('should clear selected files when Batal is clicked', async () => {
      const user = userEvent.setup();
      const { container } = renderWithQueryClient(
        <MeetingPhotoUploader meetingId={5} onUploadComplete={mockOnUploadComplete} />
      );

      const fileInput = container.querySelector('input[type="file"]') as HTMLInputElement;
      const file = new File(['photo'], 'photo.jpg', { type: 'image/jpeg' });
      await user.upload(fileInput, file);

      expect(screen.getByText('photo.jpg')).toBeInTheDocument();

      await user.click(screen.getByRole('button', { name: /Batal/i }));

      await waitFor(() => {
        expect(screen.queryByText('photo.jpg')).not.toBeInTheDocument();
      });
    });
  });
});
