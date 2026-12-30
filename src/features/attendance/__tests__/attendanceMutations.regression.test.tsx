import { describe, it, expect, vi, beforeAll, beforeEach } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { MemoryRouter } from "react-router-dom";
import type { ReactNode } from "react";

const mocks = vi.hoisted(() => ({
  classList: vi.fn(),
  classUpdate: vi.fn(),
  teacherList: vi.fn(),
  scheduleList: vi.fn(),
  scheduleStore: vi.fn(),
  subjectList: vi.fn(),
  subjectStore: vi.fn(),
  subjectUpdate: vi.fn(),
  subjectDelete: vi.fn(),
  publicSchools: vi.fn(),
  publicVerifyPin: vi.fn(),
  publicClasses: vi.fn(),
  publicSubjects: vi.fn(),
  publicSchedules: vi.fn(),
  publicQrScan: vi.fn(),
  qrStartCallback: null as ((decodedText: string) => void) | null,
}));

vi.mock("@/lib/api", () => ({
  attendanceApi: {
    classList: mocks.classList,
    classUpdate: mocks.classUpdate,
    scheduleList: mocks.scheduleList,
    scheduleStore: mocks.scheduleStore,
    subjectList: mocks.subjectList,
    subjectStore: mocks.subjectStore,
    subjectUpdate: mocks.subjectUpdate,
    subjectDelete: mocks.subjectDelete,
  },
  teacherApi: {
    list: mocks.teacherList,
  },
  publicAttendanceApi: {
    schools: mocks.publicSchools,
    verifyPin: mocks.publicVerifyPin,
    classes: mocks.publicClasses,
    subjects: mocks.publicSubjects,
    schedules: mocks.publicSchedules,
    qrScan: mocks.publicQrScan,
  },
}));

vi.mock("sonner", () => ({
  toast: {
    success: vi.fn(),
    error: vi.fn(),
    warning: vi.fn(),
  },
}));

vi.mock("@/hooks/useGeolocation", () => ({
  useGeolocation: () => ({
    latitude: null,
    longitude: null,
    error: null,
    loading: false,
  }),
}));

vi.mock("html5-qrcode", () => ({
  Html5Qrcode: class MockHtml5Qrcode {
    isScanning = false;
    async start(
      _camera: unknown,
      _config: unknown,
      onSuccess: (decodedText: string) => void
    ) {
      this.isScanning = true;
      mocks.qrStartCallback = onSuccess;
    }
    async stop() {
      this.isScanning = false;
    }
    clear() {}
  },
}));

import ClassesPage from "../ClassesPage";
import LessonSchedulePage from "../LessonSchedulePage";
import SubjectsPage from "../SubjectsPage";
import QrScannerPage from "../QrScannerPage";

function renderWithProviders(ui: ReactNode) {
  const queryClient = new QueryClient({
    defaultOptions: {
      queries: { retry: false },
      mutations: { retry: false },
    },
  });

  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>{ui}</MemoryRouter>
    </QueryClientProvider>
  );
}

describe("Attendance Pages useMutation Regression Tests (Wave 1A Hotfix)", () => {
  beforeAll(() => {
    // Radix UI Select requires PointerEvent capture & scrollIntoView APIs missing in jsdom
    if (!HTMLElement.prototype.hasPointerCapture) {
      HTMLElement.prototype.hasPointerCapture = () => false;
    }
    if (!HTMLElement.prototype.setPointerCapture) {
      HTMLElement.prototype.setPointerCapture = () => {};
    }
    if (!HTMLElement.prototype.releasePointerCapture) {
      HTMLElement.prototype.releasePointerCapture = () => {};
    }
    if (!HTMLElement.prototype.scrollIntoView) {
      HTMLElement.prototype.scrollIntoView = () => {};
    }
  });

  beforeEach(() => {
    vi.clearAllMocks();
    mocks.qrStartCallback = null;
  });

  it("ClassesPage invokes attendanceApi.classUpdate via mutationFn when saving wali kelas", async () => {
    const user = userEvent.setup();
    mocks.classList.mockResolvedValue([
      { id: 10, nama: "VII-A", students_count: 28, wali_kelas_id: 5 },
    ]);
    mocks.teacherList.mockResolvedValue({
      data: [{ id: 5, nama: "Ustadz Ahmad" }],
    });
    mocks.classUpdate.mockResolvedValue({ id: 10, wali_kelas_id: 5 });

    renderWithProviders(<ClassesPage />);

    const editBtn = await screen.findByRole("button", { name: /ubah wali/i });
    await user.click(editBtn);

    const saveBtn = await screen.findByRole("button", { name: /simpan/i });
    await user.click(saveBtn);

    await waitFor(() => {
      expect(mocks.classUpdate).toHaveBeenCalledTimes(1);
      expect(mocks.classUpdate).toHaveBeenCalledWith(10, { wali_kelas_id: 5 });
    });
  });

  it("LessonSchedulePage invokes attendanceApi.scheduleStore via mutationFn when saving slots", async () => {
    const user = userEvent.setup();
    mocks.scheduleList.mockResolvedValue([
      { jam_ke: 1, jam_mulai: "07:00:00", jam_selesai: "07:45:00" },
    ]);
    mocks.scheduleStore.mockResolvedValue({ success: true });

    renderWithProviders(<LessonSchedulePage />);

    await screen.findByText("1");
    const saveBtn = screen.getByRole("button", { name: /simpan jadwal/i });
    await user.click(saveBtn);

    await waitFor(() => {
      expect(mocks.scheduleStore).toHaveBeenCalledTimes(1);
      expect(mocks.scheduleStore).toHaveBeenCalledWith({
        slots: [{ jam_ke: 1, jam_mulai: "07:00", jam_selesai: "07:45" }],
      });
    });
  });

  it("SubjectsPage invokes subjectStore, subjectUpdate, and subjectDelete via mutationFn", async () => {
    const user = userEvent.setup();
    mocks.subjectList.mockResolvedValue([
      { id: 3, nama: "Fiqih", kode: "FQH" },
    ]);
    mocks.subjectStore.mockResolvedValue({ id: 4, nama: "Matematika", kode: "MTK" });
    mocks.subjectUpdate.mockResolvedValue({ id: 3, nama: "Fiqih Baru", kode: "FQH" });
    mocks.subjectDelete.mockResolvedValue({ success: true });

    renderWithProviders(<SubjectsPage />);

    await screen.findByText("Fiqih");

    // 1. Create
    await user.type(screen.getByPlaceholderText(/nama \(misal: matematika\)/i), "Matematika");
    await user.type(screen.getByPlaceholderText(/^kode$/i), "MTK");
    await user.click(screen.getByRole("button", { name: /tambah/i }));

    await waitFor(() => {
      expect(mocks.subjectStore).toHaveBeenCalledWith({ nama: "Matematika", kode: "MTK" });
    });

    // 2. Delete (second icon button in the row)
    const row = screen.getByText("Fiqih").closest("div")?.parentElement;
    const rowButtons = row ? Array.from(row.querySelectorAll("button")) : [];
    expect(rowButtons.length).toBe(2);

    // Edit first
    await user.click(rowButtons[0]);
    const editInputs = screen.getAllByDisplayValue("Fiqih");
    await user.clear(editInputs[0]);
    await user.type(editInputs[0], "Fiqih Baru");
    const editRowButtons = Array.from(
      editInputs[0].closest("div")?.querySelectorAll("button") ?? []
    );
    await user.click(editRowButtons[0]);

    await waitFor(() => {
      expect(mocks.subjectUpdate).toHaveBeenCalledWith(3, {
        nama: "Fiqih Baru",
        kode: "FQH",
      });
    });

    // Now delete
    const refreshedRow = (await screen.findByText("Fiqih")).closest("div")?.parentElement;
    const refreshedButtons = refreshedRow
      ? Array.from(refreshedRow.querySelectorAll("button"))
      : [];
    await user.click(refreshedButtons[1]);

    await waitFor(() => {
      expect(mocks.subjectDelete).toHaveBeenCalledWith(3);
    });
  });

  it("QrScannerPage invokes publicAttendanceApi.qrScan via mutationFn upon QR decode", async () => {
    const user = userEvent.setup();
    mocks.publicSchools.mockResolvedValue([{ id: 7, nama: "MI Ma'arif 01" }]);
    mocks.publicVerifyPin.mockResolvedValue({ success: true });
    mocks.publicClasses.mockResolvedValue([]);
    mocks.publicSubjects.mockResolvedValue([]);
    mocks.publicSchedules.mockResolvedValue([]);
    mocks.publicQrScan.mockResolvedValue({
      success: true,
      message: "Absensi guru tercatat",
      user_name: "Ustadz Budi",
      attendance_status: "Hadir",
    });

    renderWithProviders(<QrScannerPage />);

    // Select school via Radix Select trigger or enter PIN after selecting school
    const selectTrigger = screen.getByRole("combobox");
    await user.click(selectTrigger);
    const schoolOption = await screen.findByText("MI Ma'arif 01");
    await user.click(schoolOption);

    await user.type(screen.getByPlaceholderText("••••••"), "123456");
    await user.click(screen.getByRole("button", { name: /verify & launch/i }));

    const guruModeBtn = await screen.findByRole("button", { name: /guru \/ staff/i });
    await user.click(guruModeBtn);

    const startBtn = await screen.findByRole("button", { name: /mulai scanning/i });
    await user.click(startBtn);

    await waitFor(() => {
      expect(mocks.qrStartCallback).not.toBeNull();
    });

    mocks.qrStartCallback?.("TEACHER-QR-001");

    await waitFor(() => {
      expect(mocks.publicQrScan).toHaveBeenCalledWith(7, "123456", "TEACHER-QR-001", "teacher");
      expect(screen.getByText("Ustadz Budi")).toBeInTheDocument();
    });
  });
});
