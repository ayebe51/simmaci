# AGENTS.md — SIMMACI Architecture Blueprint & Engineering Single Source of Truth

> **Otoritas Dokumen:** Principal Systems Architect & Technical Lead  
> **Organisasi:** Pengurus Cabang Lembaga Pendidikan Ma'arif NU Kabupaten Cilacap  
> **Status:** Active Standard — Living Architecture Blueprint & Operational Directive  
> **Target Audiens:** AI Coding Agents, Autonomous Bots, dan Software Engineers Core Team  
> **Klasifikasi:** Internal Engineering Reference (Single Source of Truth)

---

## 1. EXECUTIVE OVERVIEW & DOMAIN CONTEXT

### 1.1. Fungsi Strategis SIMMACI
**SIMMACI** (*Sistem Informasi Manajemen LP Ma'arif NU Cilacap* — [simmaci.com](https://simmaci.com)) adalah platform tata kelola kelembagaan, administrasi sumber daya manusia (SDM), dan otomatisasi legalitas pendidikan terpusat di bawah naungan Pengurus Cabang LP Ma'arif NU Kabupaten Cilacap, Jawa Tengah.

Sistem ini memegang mandat operasional tingkat tinggi dengan skala data aktif:
- **207 Entitas Madrasah / Sekolah Aktif** yang tersebar di 24 Majelis Wakil Cabang (MWC) / Kecamatan se-Kabupaten Cilacap, mencakup jenjang Raudhatul Athfal (RA), Madrasah Ibtidaiyah (MI), Madrasah Tsanawiyah (MTs), hingga Madrasah Aliyah (MA) dan Sekolah Menengah Kejuruan (SMK).
- **1.942 Tenaga Pendidik & Kependidikan (Guru & Tendik)** aktif dengan status kepegawaian Guru Tetap Yayasan (GTY), Guru Tidak Tetap (GTT), Pegawai Tetap Yayasan (PTY), Pegawai Tidak Tetap (PTT), dan Aparatur Sipil Negara (ASN / PNS DPK).
- **39.400+ Peserta Didik Aktif** yang tercatat dalam pangkalan data terpusat, terintegrasi dengan Nomor Induk Siswa Nasional (NISN) dan Nomor Pokok Sekolah Ma'arif Nahdlatul Ulama (NPSMNU).

### 1.2. Alur Bisnis Inti (Core Business Workflows)

```
[ Operator Madrasah (Maker) ]
         │  Mengunggah usulan SK & Berkas Syarat via Web Form / Excel
         ▼
[ Verifikator / Admin Yayasan (Checker) ]
         │  Audit kelengkapan berkas, ijazah, masa kerja & validitas data
         ▼
[ Super Admin / Ketua Cabang (Signer / Approver) ]
         │  Persetujuan final, penjatahan nomor resmi, & digital signature
         ▼
[ Batch Decree Generator / Redis Queue ]
         │  Injeksi template .docx, stempel QR Code, render PDF siap cetak
         ▼
[ Portal Verifikasi Publik / Arsip Digital ]
```

1. **Maker-Checker & Segregation of Duties (Alur Verifikasi Berjenjang):**
   - **Maker (Operator Madrasah):** Menginput permohonan SK, mutasi guru/siswa, dan pembaruan profil madrasah. Operator hanya memiliki akses tulis pada entitas madrasah tempat akunnya terikat (`school_id`).
   - **Checker (Admin Yayasan / Verifikator Cabang):** Memverifikasi integritas dokumen, validitas ijazah legalisir, surat permohonan kepala madrasah, kecocokan tanggal pengangkatan (TMT), dan memeriksa apakah usulan memiliki konflik dengan data kepegawaian yang telah ada.
   - **Approver / Signer (Super Admin / Ketua LP Ma'arif NU):** Melakukan eksekusi persetujuan akhir (*Approval*), penolakan beralasan (*Rejection*), atau pengembalian revisi (*Revision Required*). Saat status disetujui, sistem secara otomatis mengunci nomor SK resmi, mencatat riwayat pada `approval_histories`, dan menerbitkan notifikasi otomatis.

2. **Batch Decree Generator (Otomasi Penerbitan SK Massal):**
   - Pemrosesan dokumen hukum legalitas madrasah dalam volume besar tanpa mengorbankan integritas dokumen fisik.
   - Menggabungkan mesin antrean latar belakang ([ProcessBulkSkSubmission.php](file:///d:/apss-source/SIMMACI/backend/app/Jobs/ProcessBulkSkSubmission.php)) berbasis Redis dengan mesin template dokumen ([PHPWord](https://github.com/PHPOffice/PHPWord) & [docxtemplater](https://github.com/open-xml-templating/docxtemplater)) untuk menghasilkan berkas `.docx` dan ekspor `.pdf`.
   - Penyematan QR Code dinamis terenkripsi HMAC SHA-256 yang merujuk langsung ke endpoint verifikasi publik ([SkVerificationController.php](file:///d:/apss-source/SIMMACI/backend/app/Http/Controllers/Api/SkVerificationController.php)), dengan perhitungan masa kedaluwarsa dokumen (*runtime expiry calculation*) tepat 1 tahun pasca tanggal penetapan tanpa modifikasi destruktif pada skema database.

3. **Isolasi Data Multi-Tenant Antar-Madrasah (Defense-in-Depth):**
   - SIMMACI menerapkan isolasi penyewa (*multi-tenant*) berlapis ganda (Dual-Layer Guard) untuk menjamin madrasah A tidak dapat membaca, memodifikasi, atau mengekspor data madrasah B:
     - **Application Layer:** Eloquent Global Scope via [TenantScope.php](file:///d:/apss-source/SIMMACI/backend/app/Models/Scopes/TenantScope.php) dan trait [HasTenantScope.php](file:///d:/apss-source/SIMMACI/backend/app/Traits/HasTenantScope.php). Setiap query yang dijalankan oleh pengguna ber-role `operator` otomatis disaring dengan predikat `WHERE school_id = ?`.
     - **Database Layer:** PostgreSQL 16 Native Row-Level Security (RLS) pada tabel-tabel sensitif (`schools`, `teachers`, `students`, `sk_documents`) dengan kebijakan `CREATE POLICY tenant_isolation_{table} ON {table} USING (...)`.
     - **Validation Layer:** Aturan validasi unik per-penyewa melalui [UniqueForTenant.php](file:///d:/apss-source/SIMMACI/backend/app/Rules/UniqueForTenant.php) yang membatasi duplikasi data dalam lingkup madrasah yang sama, sembari mengidentifikasi konflik kepemilikan antar-madrasah (misal: duplikasi NISN siswa).

---

## 2. TECH STACK & RUNTIME ARCHITECTURE

```
┌────────────────────────────────────────────────────────────────────────┐
│                          KLIEN BROWSER / PWA                           │
│     React 19 + TypeScript + Vite + Tailwind CSS + TanStack Query       │
└──────────────────────────────────┬─────────────────────────────────────┘
                                   │ HTTPS / WSS
                                   ▼
┌────────────────────────────────────────────────────────────────────────┐
│                   INGRESS & REVERSE PROXY (Coolify)                    │
│            Traefik v3 (SSL Let's Encrypt) + Nginx In-Container         │
└──────────────────┬───────────────────────────────┬─────────────────────┘
                   │ /api                          │ /api/minio
                   ▼                               ▼
┌──────────────────────────────────────┐  ┌──────────────────────────────┐
│        BACKEND APPLICATION           │  │   OBJECT STORAGE (S3 COMPAT) │
│       PHP 8.3+ / Laravel 12          │  │       MinIO Chainguard       │
│  RESTful API + Sanctum + ActivityLog │  │   Bucket: simmaci-storage    │
└──────────┬────────────────┬──────────┘  └──────────────────────────────┘
           │                │
           ▼                ▼
┌────────────────────┐  ┌────────────────────────────────────────────────┐
│ DATABASE CLUSTER   │  │ QUEUE & SCHEDULER                              │
│ PostgreSQL 16      │  │ Redis 7 Alpine (DB 2)                          │
│ ACID + RLS + Locks │  │ Worker: ProcessBulkSkSubmission, Cron Schedule │
└────────────────────┘  └────────────────────────────────────────────────┘
```

### 2.1. Backend Runtime
- **PHP Version:** **PHP 8.3+** (Runtime produksi VPS Ubuntu & CI Runner). *Catatan konfigurasi:* [composer.json](file:///d:/apss-source/SIMMACI/backend/composer.json) mendefinisikan batas minimum `"php": "^8.2"`, namun seluruh lingkungan rilis dan pipeline build GitHub Actions distandardisasi pada target runtime PHP 8.3.
- **Framework:** **Laravel 12** (`laravel/framework: ^12.0`).
- **Autentikasi & Otorisasi:** Token-based API Authentication via [Laravel Sanctum](file:///d:/apss-source/SIMMACI/backend/vendor/laravel/sanctum) (`^4.3`) dipadukan dengan RBAC ([Spatie Laravel Permission](file:///d:/apss-source/SIMMACI/backend/vendor/spatie/laravel-permission) `^7.2`) dan custom role routing (`super_admin`, `admin_yayasan`, `operator`).
- **Audit Logging:** [Spatie Laravel Activitylog](file:///d:/apss-source/SIMMACI/backend/vendor/spatie/laravel-activitylog) (`^4.9`) dengan custom wrapper [AuditLogTrait.php](file:///d:/apss-source/SIMMACI/backend/app/Traits/AuditLogTrait.php) untuk melacak setiap mutasi data per-madrasah.
- **Queue & Background Jobs:** Driver Redis terisolasi (`QUEUE_CONNECTION=redis`) dengan supervisor worker `php artisan queue:work redis --tries=3 --timeout=3600 --sleep=3 --max-jobs=500`.

### 2.2. Database & Data Integrity Layer
- **Mesin Basis Data:** **PostgreSQL 16 Alpine** (`postgres:16-alpine`).
- **Karakteristik Skema:**
  - Full ACID compliance dengan isolasi transaksi multi-tabel.
  - Foreign key constraints dengan pengamanan `RESTRICT` dan soft-deletes (`deleted_at`) pada entitas utama guna mencegah *accidental cascade data loss*.
  - Indeks komposit teroptimasi untuk query performa tinggi (`schools(id, status)`, `teachers(school_id, status_kepegawaian)`, `sk_documents(school_id, status, tahun_ajaran)`, `approval_histories(document_id, document_type)`).
  - Row-Level Security (RLS) aktif pada level PostgreSQL engine untuk isolasi data madrasah.
  - **Pessimistic Locking (`lockForUpdate`):** Digunakan secara ketat pada penjatahan nomor dokumen berikutnya (`reserveNomor`), pencatatan presensi rapat massal, serta proses commit impor data untuk mengeliminasi race conditions dan nomor ganda.

### 2.3. Frontend Architecture
- **Framework & Runtime:** **React 19** (`react: ^19.2.0`, `react-dom: ^19.2.0`), **TypeScript** (`~5.9.3`), dan **Vite** (`^6.0.5`).
- **Styling & UI Primitives:** **Tailwind CSS** (`^3.4.17`), **Shadcn/UI**, dan **Radix UI Primitives** (`@radix-ui/react-*`).
- **State & Data Fetching:** **TanStack React Query v5** (`@tanstack/react-query: ^5.90.12`) terintegrasi dengan client terpusat [src/lib/api.ts](file:///d:/apss-source/SIMMACI/src/lib/api.ts) yang menangani injeksi bearer token, header normalisasi, dan penanganan respon HTTP terstruktur.
- **Form & Skema Validasi:** **React Hook Form** (`^7.69.0`) dipadukan dengan **Zod** (`^4.2.1`).
- **Offline-First & PWA Capabilities:** Didukung oleh [vite-plugin-pwa](file:///d:/apss-source/SIMMACI/node_modules/vite-plugin-pwa) (`^1.2.0`) dan IndexedDB (`idb`) queue untuk modul scanner presensi rapat offline ([src/lib/__tests__/offlineQueue.test.ts](file:///d:/apss-source/SIMMACI/src/lib/__tests__/offlineQueue.test.ts)).
- **Dokumentasi & Tipografi Dokumen:** Didukung oleh [PizZip](https://github.com/open-xml-templating/pizzip), [Docxtemplater](https://github.com/open-xml-templating/docxtemplater), dan [Mammoth.js](https://github.com/mwilliamson/mammoth.js).

### 2.4. Testing & DevSecOps Ecosystem
- **Test Framework:** **PHPUnit 11** (`phpunit/phpunit: ^11.5.50`) dan **Pest PHP** di backend; **Vitest 4** (`vitest: ^4.1.4`) dan **Playwright** (`@playwright/test: ^1.57.0`) di frontend.
- **Skala Otomasi Pengujian:** **>1.800 automated test cases/assertions** yang mencakup:
  - 882+ Backend Feature/Unit test methods (mencakup edge cases tanggal, batch size 8–30 guru, RLS leak mitigation, bypass injection protection, sanitasi rumus ekspor spreadsheet).
  - 50+ Frontend Vitest Unit/Component/Property-based tests.
  - End-to-End Playwright suites untuk autentikasi dan alur pemindaian.
- **Validasi Regresi CI/CD:** GitHub Actions workflow ([.github/workflows/main.yml](file:///d:/apss-source/SIMMACI/.github/workflows/main.yml)) mengeksekusi PHP 8.3 CI + PostgreSQL 16 service container + Vitest offline queue + Vite production build pada setiap *push* dan *pull request* ke branch `main`.

### 2.5. Infrastruktur, Containerization, & Deployment
- **Sistem Operasi Host:** Linux VPS Ubuntu 22.04/24.04 LTS.
- **Orkestrasi:** **Docker & Docker Compose** ([docker-compose.coolify.yml](file:///d:/apss-source/SIMMACI/docker-compose.coolify.yml)) dikelola melalui **Coolify PaaS**.
- **Container Topology:**
  1. `simmaci-backend`: PHP-FPM / Nginx container (port internal 80).
  2. `simmaci-frontend`: Nginx Alpine serving bundle React SPA + Proxy `/api` & `/api/minio`.
  3. `simmaci-queue`: Dedicated background worker untuk antrean Redis (`tries=3`, `timeout=3600`).
  4. `simmaci-scheduler`: Laravel cron scheduler loop (`sleep 60`).
  5. `simmaci-db`: PostgreSQL 16 Alpine container dengan volume persisten `postgres-data`.
  6. `simmaci-redis`: Redis 7 Alpine dengan kata sandi terproteksi.
  7. `simmaci-minio`: S3-compatible object storage server (`simmaci-storage`).
  8. `simmaci-waha`: WhatsApp HTTP API gateway (`devlikeapro/waha`).
- **Reverse Proxy & Routing:** Traefik v3 mengelola sertifikat SSL Let's Encrypt otomatis, retry middleware, dan routing domain ganda:
  - `https://simmaci.com` -> Frontend SPA.
  - `https://simmaci.com/api/*` & `https://api.simmaci.com` -> Backend Laravel.
  - `https://simmaci.com/api/minio/*` -> MinIO S3 storage gateway.

---

## 3. NON-NEGOTIABLE ENGINEERING RULES (ATURAN REKAYASA WAJIB)

Sebagai arsitek atau developer yang beroperasi di repositori ini, aturan-aturan di bawah ini adalah **HUKUM PATEN (NON-NEGOTIABLE)**. Setiap pelanggaran akan otomatis ditolak pada tahapan Code Review dan Automated CI.

### 3.1. Clean Architecture: Zero Fat Controller
- **Larangan Keras:** DILARANG KERAS menaruh logika bisnis (*business logic*), kalkulasi tanggal, formatting string, pembuatan file, query Eloquent multi-join yang rumit, atau mutasi data transaksi di dalam file Controller.
- **Tanggung Jawab Controller:** Controller API ([backend/app/Http/Controllers/Api/](file:///d:/apss-source/SIMMACI/backend/app/Http/Controllers/Api/)) HANYA berwenang:
  1. Menerima request HTTP.
  2. Memvalidasi payload menggunakan dedicated **Form Request** ([backend/app/Http/Requests/](file:///d:/apss-source/SIMMACI/backend/app/Http/Requests/)).
  3. Mengirim input ke **Service Class** ([backend/app/Services/](file:///d:/apss-source/SIMMACI/backend/app/Services/)) atau men-dispatch **Job** antrean ([backend/app/Jobs/](file:///d:/apss-source/SIMMACI/backend/app/Jobs/)).
  4. Mengembalikan respons JSON standar melalui [ApiResponse trait](file:///d:/apss-source/SIMMACI/backend/app/Traits/ApiResponse.php) (`successResponse`, `errorResponse`, `validationErrorResponse`, `paginatedResponse`).
- **Contoh Penegakan:**
  ```php
  // BENAR: Ringkas, deklaratif, terdelegasi
  public function store(StoreSkPemberhentianRequest $request, SkPemberhentianService $service): JsonResponse
  {
      $sk = $service->createPemberhentian($request->validated(), $request->user());
      return $this->successResponse($sk, 'SK Pemberhentian berhasil diajukan.', 201);
  }

  // SALAH: Fat controller, manipulasi data dan DB query bertebaran di controller
  public function store(Request $request) {
      $request->validate([...]);
      DB::table('sk_documents')->insert([...]); // DILARANG!
      // 100 baris kode logika formatting dan kalkulasi tanggal...
  }
  ```

### 3.2. Integritas Transaksi Multi-Tabel (Mandatory `DB::transaction()`)
- Setiap kali suatu operasi bisnis melibatkan mutasi (INSERT, UPDATE, DELETE) pada **lebih dari satu tabel basis data**, operasi tersebut **WAJIB** dibungkus dalam blok `DB::transaction(function () { ... })`.
- Tidak boleh ada kondisi di mana tabel A berhasil diperbarui namun tabel B gagal, menyisakan data yatim (*orphaned data*) atau inkonsistensi status.
- Gunakan *type-safe exceptions* agar transaksi melakukan rollback otomatis ketika terjadi kesalahan sistem, jaringan, atau validasi downstream.

### 3.3. Standar Pengerasan Tanggal (Strict Date Rules)
Berdasarkan hasil Root Cause Analysis ([SK_SUBMISSION_DATE_VALIDATION_RCA.md](file:///d:/apss-source/SIMMACI/SK_SUBMISSION_DATE_VALIDATION_RCA.md)), audit implementasi P0 ([P0_BULK_SK_DATE_VALIDATION_REPORT.md](file:///d:/apss-source/SIMMACI/P0_BULK_SK_DATE_VALIDATION_REPORT.md)), dan penerimaan final P0 ([P0_FINAL_ACCEPTANCE_REPORT.md](file:///d:/apss-source/SIMMACI/P0_FINAL_ACCEPTANCE_REPORT.md)):

1. **Penolakan Format Numerik Ambigu pada Input Excel Guru:**
   - Seluruh baris data guru dalam file Excel (kolom `Tanggal Lahir`, `TMT`, `TTL`, dll.) **WAJIB** menggunakan nama bulan baku bahasa Indonesia (misal: `"11 Agustus 1992"`) atau singkatan baku 3-huruf (`"11 Agu 1992"`).
   - Format tanggal numerik ambigu berikut **MUTLAK DITOLAK** dengan HTTP 422:
     - `11/12/2022`, `11-12-2022`, `11.12.2022` (Ambiguitas Hari vs Bulan).
     - `2022-12-11`, `12/11/22`, `11122022` (Format ISO numerik atau numerik murni).
     - Serial number Excel polos tanpa konteks format tanggal (misal: `44876`).
     - Tanggal dengan ketidaksesuaian kalender nyata (misal: `31 Februari 2023`).
   - Validasi ini dijalankan oleh [StrictDateValidationService.php](file:///d:/apss-source/SIMMACI/backend/app/Services/StrictDateValidationService.php). Dilarang keras menonaktifkan, melonggarkan, atau me-bypass validasi ini demi kenyamanan sementara.

2. **Pemisahan Validasi Metadata Formulir vs Baris Excel:**
   - Metadata formulir pengajuan SK (`nomor_permohonan`, `tanggal_permohonan`) berada pada **root payload** dan divalidasi terpisah menggunakan aturan standar formulir Laravel: `'tanggal_permohonan' => 'nullable|date_format:Y-m-d'`.
   - DILARANG KERAS menyuntikkan (*inject*) `tanggal_permohonan` formulir ke dalam array `documents.*` milik baris Excel.
   - Pengecekan `StrictDateValidationService::validateRows()` harus selalu mengecualikan key formulir: `excludedKeys: ['tanggal_permohonan']`.

3. **Pembedaan Sumber Kesalahan (Zero False Blame on Excel):**
   - Apabila input formulir web tanggal tidak valid, respons 422 harus ditangani sebagai *Form Validation Error* biasa melalui notifikasi toast.
   - Respons 422 hanya boleh menampilkan dialog modal kesalahan Excel ([DateValidationErrorDialog.tsx](file:///d:/apss-source/SIMMACI/src/components/common/DateValidationErrorDialog.tsx)) jika backend secara eksplisit mengirimkan atribut `'source' => 'excel'` dan array `date_errors`. Dialog dilarang keras menyalahkan berkas Excel bila sumber kesalahannya berasal dari input formulir.

### 3.4. Pencegahan Race Condition & Penomoran Dokumen
- Penomoran resmi Surat Keputusan LP Ma'arif (`nomor_sk`) berformat `REQ/{year}/{NNNN}` dan `NOMOR/{kode}/{bulan}/{tahun}`.
- Saat melakukan reservasi nomor urut dalam batch atau concurrency tinggi, WAJIB menggunakan metode [SkDocument::generateNomorSk()](file:///d:/apss-source/SIMMACI/backend/app/Models/SkDocument.php) atau mekanisme `DB::transaction()` ber-pessimistic lock.
- Sistem harus memiliki toleransi benturan nomor (*collision retry loop*) hingga 5 kali percobaan jika mendeteksi SQLSTATE `23505` (Unique Violation).

### 3.5. Zero-Tolerance Test Regression
- Setiap penambahan fitur baru, perbaikan bug (*bugfix*), atau refaktorisasi arsitektur **WAJIB** disertai dengan pengujian otomatis:
  - Backend: Feature Test atau Unit Test di [backend/tests/](file:///d:/apss-source/SIMMACI/backend/tests/).
  - Frontend: Component Test atau Unit Test di `src/**/*.test.ts(x)`.
- Seluruh test suite yang berkaitan dengan modul yang dimodifikasi harus berstatus **100% PASS** sebelum branch digabungkan atau dirilis ke server produksi.
- Dilarang keras mengubah assertions pengujian menjadi *dummy* atau men-skip test yang gagal tanpa persetujuan arsitektur formal.

### 3.6. Standar Kemurnian Database Migration (Schema-Only)
- File di `backend/database/migrations/` **WAJIB** murni untuk perubahan skema (tabel, kolom, indeks, constraint, RLS policy).
- DILARANG KERAS menaruh data-fix insidental atau koreksi skor/record satu-kali di dalam file migration. Gunakan Artisan command satu-kali (`app/Console/Commands/`) dengan guard idempotensi dan audit log.

---

## 4. DIRECTORY MAP & CRITICAL ENTRY POINTS

### 4.1. Backend Directory Structure (`backend/`)

| Path Direktori / Berkas | Peran Arsitektur & Deskripsi |
|---|---|
| [backend/app/Http/Controllers/Api/](file:///d:/apss-source/SIMMACI/backend/app/Http/Controllers/Api/) | **API Controllers Layer:** Entry point HTTP request. Berisi `SkDocumentController.php`, `SkVerificationController.php`, `TeacherController.php`, `SchoolController.php`, `MeetingController.php`, `WaBlastController.php`, dll. |
| [backend/app/Services/](file:///d:/apss-source/SIMMACI/backend/app/Services/) | **Core Service Layer:** Otak logika bisnis. Berisi `StrictDateValidationService.php`, `NormalizationService.php`, `SkTemplateService.php`, `SkPemberhentianService.php`, `TeacherService.php`, `DashboardCacheService.php`, dll. |
| [backend/app/Jobs/](file:///d:/apss-source/SIMMACI/backend/app/Jobs/) | **Asynchronous Queue Jobs:** Eksekusi beban tinggi. Berisi `ProcessBulkSkSubmission.php`, `GenerateSkDocxJob.php`, `ImportTeachersJob.php`, `SendBlastJob.php`. |
| [backend/app/Http/Requests/](file:///d:/apss-source/SIMMACI/backend/app/Http/Requests/) | **Form Requests:** Validasi input ketat per-fitur (`SkDocument/`, `Teacher/`, `Meeting/`, `Student/`, `Auth/`). |
| [backend/app/Models/](file:///d:/apss-source/SIMMACI/backend/app/Models/) | **Eloquent Models:** Definisi skema, relasi, mutator, cast, dan scopes (`School.php`, `Teacher.php`, `Student.php`, `SkDocument.php`, `User.php`, `Meeting.php`). |
| [backend/app/Models/Scopes/TenantScope.php](file:///d:/apss-source/SIMMACI/backend/app/Models/Scopes/TenantScope.php) | **Multi-Tenant Filter:** Global Scope Eloquent yang mengisolasi query data per `school_id`. |
| [backend/app/Traits/HasTenantScope.php](file:///d:/apss-source/SIMMACI/backend/app/Traits/HasTenantScope.php) | **Multi-Tenant Trait:** Otomatisasi pendaftaran TenantScope dan pengisian `school_id` saat create. |
| [backend/app/Traits/ApiResponse.php](file:///d:/apss-source/SIMMACI/backend/app/Traits/ApiResponse.php) | **Standard Response Trait:** Penyeragaman payload JSON untuk seluruh endpoint API. |
| [backend/app/Rules/UniqueForTenant.php](file:///d:/apss-source/SIMMACI/backend/app/Rules/UniqueForTenant.php) | **Tenant Validation Rule:** Validasi keunikan data yang sadar penyewa (*tenant-aware*). |
| [backend/public/templates/](file:///d:/apss-source/SIMMACI/backend/public/templates/) & [public/templates/](file:///d:/apss-source/SIMMACI/public/templates/) | **Master Document Templates (`.docx`):** Template resmi SK Yayasan (`sk-gty-template.docx`, `sk-gtt-template.docx`, `sk-tendik-template.docx`, `sk-kamad pns-template.docx`, `sk-kamad non pns-template.docx`, `sk-plt kamad-template.docx`, `sk-pemberhentian-template.docx`). |
| [backend/database/migrations/](file:///d:/apss-source/SIMMACI/backend/database/migrations/) | **Database Migrations:** Definisi skema basis data PostgreSQL, indeks komposit, RLS policies, dan view. |
| [backend/tests/](file:///d:/apss-source/SIMMACI/backend/tests/) | **Automated Test Suites:** Feature & Unit tests (`Feature/BulkSkDateValidationP0Test.php`, `Feature/MeetingControllerTest.php`, `Unit/Services/StrictDateValidationServiceTest.php`, dll.). |

### 4.2. Frontend Directory Structure (`src/`)

| Path Direktori / Berkas | Peran Arsitektur & Deskripsi |
|---|---|
| [src/features/sk-management/](file:///d:/apss-source/SIMMACI/src/features/sk-management/) | **Modul SK Digital & Generator:** Fitur terkompleks SIMMACI. Mengelola dashboard SK, form pengajuan satuan/massal, revisi, template generator, dan pencetakan SK. |
| ├── [components/BulkSkSubmission.tsx](file:///d:/apss-source/SIMMACI/src/features/sk-management/components/BulkSkSubmission.tsx) | Komponen pengajuan SK massal via Excel & surat permohonan. |
| ├── [SkDashboardPage.tsx](file:///d:/apss-source/SIMMACI/src/features/sk-management/SkDashboardPage.tsx) | Monitoring analitik status SK di tingkat cabang dan madrasah. |
| ├── [SkGeneratorCenterPage.tsx](file:///d:/apss-source/SIMMACI/src/features/sk-management/SkGeneratorCenterPage.tsx) | Halaman sentral generator SK massal dengan preview live dan ekspor docx/pdf. |
| ├── [SkTemplateManagementPage.tsx](file:///d:/apss-source/SIMMACI/src/features/sk-management/SkTemplateManagementPage.tsx) | Pengelolaan template `.docx` master dan pemetaan placeholder tags. |
| └── [utils/](file:///d:/apss-source/SIMMACI/src/features/sk-management/utils/) | Utilitas kalkulasi periode SK, deteksi gelar, format nomor urut, dan parsing tanggal. |
| [src/features/approval/](file:///d:/apss-source/SIMMACI/src/features/approval/) | **Modul Verifikasi & Persetujuan Yayasan:** Alur Checker/Approver untuk memverifikasi berkas SK dan ijazah guru ([YayasanApprovalPage.tsx](file:///d:/apss-source/SIMMACI/src/features/approval/YayasanApprovalPage.tsx)). |
| [src/features/schools/](file:///d:/apss-source/SIMMACI/src/features/schools/) | **Modul Lembaga/Madrasah:** Profil 207 sekolah, SK penetapan, statistik, dan kepala madrasah. |
| [src/features/sdm/](file:///d:/apss-source/SIMMACI/src/features/sdm/) | **Modul SDM Guru & Tendik:** Data pokok 1.942 guru, verifikasi ijazah, NUPTK, dan riwayat mengajar. |
| [src/features/meetings/](file:///d:/apss-source/SIMMACI/src/features/meetings/) | **Modul Pertemuan & Presensi QR:** Manajemen rapat cabang, scanner QR offline-first, dan ekspor LPJ 1-klik. |
| [src/features/wa-blast/](file:///d:/apss-source/SIMMACI/src/features/wa-blast/) | **Modul Notifikasi WhatsApp:** Pengiriman broadcast pesan resmi yayasan terintegrasi WAHA/GoWa. |
| [src/lib/api.ts](file:///d:/apss-source/SIMMACI/src/lib/api.ts) | **Centralized API Client:** Axios instance dengan interceptor token Sanctum, error parsing, dan definisi method API seluruh modul. |
| [src/components/common/DateValidationErrorDialog.tsx](file:///d:/apss-source/SIMMACI/src/components/common/DateValidationErrorDialog.tsx) | **Komponen Dialog Validasi Tanggal:** Menampilkan tabel rincian error tanggal dengan pemisahan sumber error formulir vs file Excel. |

### 4.3. Arsip Laporan Audit & RCA Historis (Mandatory References)
Setiap pengembang maupun AI Agent wajib memahami preseden teknis dan solusi yang telah disepakati pada audit-audit sebelumnya:
1. [SK_SUBMISSION_DATE_VALIDATION_RCA.md](file:///d:/apss-source/SIMMACI/SK_SUBMISSION_DATE_VALIDATION_RCA.md) — Analisis akar masalah kegagalan pengajuan SK bulk akibat format tanggal dan timeout worker.
2. [P0_BULK_SK_DATE_VALIDATION_REPORT.md](file:///d:/apss-source/SIMMACI/P0_BULK_SK_DATE_VALIDATION_REPORT.md) — Laporan teknis implementasi remediasi P0 validasi tanggal dan perbaikan crash counter job.
3. [P0_FINAL_ACCEPTANCE_REPORT.md](file:///d:/apss-source/SIMMACI/P0_FINAL_ACCEPTANCE_REPORT.md) — Bukti verifikasi acceptance batch 8, 10, 12, 20, dan 30 guru dengan zero data corruption.
4. [P1_1_EXCEL_DATE_PARSER_REPORT.md](file:///d:/apss-source/SIMMACI/P1_1_EXCEL_DATE_PARSER_REPORT.md) — Standarisasi parser tanggal Excel dan penanganan variasi singkatan bahasa Indonesia.
5. [P1_2_TEACHER_IMPORT_COMMIT_REPORT.md](file:///d:/apss-source/SIMMACI/P1_2_TEACHER_IMPORT_COMMIT_REPORT.md) — Pengerasan transaksi commit impor data guru massal.
6. [LAPORAN_PENGUJIAN_DAN_HARDENING_OKTOBER_2026.md](file:///d:/apss-source/SIMMACI/LAPORAN_PENGUJIAN_DAN_HARDENING_OKTOBER_2026.md) — Audit operasional Q4 2026 untuk modul presensi PWA, HMAC security, dan offsite backup.
7. [SECURITY-AUDIT-CSRF-CORS-HTTPS-PRODUCTION.md](file:///d:/apss-source/SIMMACI/SECURITY-AUDIT-CSRF-CORS-HTTPS-PRODUCTION.md) — Pengerasan domain stateful Sanctum, CORS header, dan HTTPS redirection di reverse proxy.

---

## 5. RUNBOOK & STANDARD COMMANDS

Gunakan perintah-perintah resmi di bawah ini saat melakukan pengujian, pemeliharaan basis data, atau deployment.

### 5.1. Eksekusi Pengujian Otomatis (Testing)

```bash
# ── BACKEND TESTING (Laravel / PHPUnit) ──────────────────────────────────
# Masuk ke direktori backend terlebih dahulu
cd backend

# 1. Jalankan seluruh test suite backend
php artisan test

# 2. Jalankan test suite dengan pembersihan konfigurasi terlebih dahulu
php artisan config:clear && php artisan test

# 3. Jalankan file test spesifik (contoh: Validasi Tanggal P0)
php artisan test tests/Feature/BulkSkDateValidationP0Test.php

# 4. Jalankan grup test berdasarkan nama filter class atau method
php artisan test --filter=BulkSkDateValidationP0Test
php artisan test --filter="test_bulk_sk_sync_accepts_root_tanggal_permohonan"

# 5. Jalankan seluruh rangkaian test modul SK & Pengerasan Tanggal (P0 + Regresi)
php artisan test \
  tests/Feature/BulkSkDateValidationP0Test.php \
  tests/Feature/BulkSkRequestTest.php \
  tests/Feature/StrictDateImportIntegrationTest.php \
  tests/Unit/Services/StrictDateValidationServiceTest.php \
  tests/Unit/SkDocumentNotificationTest.php \
  tests/Feature/BulkSkImportPreservationTest.php \
  tests/Feature/NormalizationIntegrationTest.php

# ── FRONTEND TESTING (Vitest & Playwright) ──────────────────────────────
# Dari root repositori SIMMACI

# 1. Jalankan pengujian unit offline queue IndexedDB
npm run test:offline

# 2. Jalankan pengujian komponen Vitest untuk Bulk SK P0
npx vitest run src/features/sk-management/components/BulkSkSubmission.p0.test.tsx

# 3. Jalankan seluruh pengujian utilitas tanggal frontend
npx vitest run src/features/sk-management/utils/parseIndonesianDate.test.ts

# 4. Jalankan End-to-End (E2E) Test via Playwright
npm run test:e2e

# ── SCRIPT PENGUJIAN REGRESI LENGKAP 1-KLIK ────────────────────────────
# Menjalankan frontend unit test + build check + backend feature tests
bash scripts/run-all-tests.sh
```

### 5.2. Skema Basis Data & Migrasi (PostgreSQL)

```bash
cd backend

# 1. Cek status migrasi basis data
php artisan migrate:status

# 2. Jalankan migrasi baru di lingkungan lokal / staging
php artisan migrate

# 3. Jalankan migrasi di lingkungan produksi (--force wajib)
php artisan migrate --force

# 4. Rollback batch migrasi terakhir jika terjadi anomali
php artisan migrate:rollback --step=1

# 5. Jalankan Database Seeder (Hanya di lingkungan lokal / testing)
php artisan db:seed
```

### 5.3. Pembersihan Cache, Konfigurasi, & Optimasi Produksi

```bash
cd backend

# ── PEMBERSIHAN TOTAL (DEVELOPMENT & POST-DEPLOYMENT) ───────────────────
# Membersihkan seluruh cache: config, route, view, event, dan application cache
php artisan optimize:clear

# Atau bersihkan secara individual jika diperlukan:
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan cache:clear

# ── CACHING PRODUKSI (WAJIB SETIAP KALI SELESAI DEPLOY) ────────────────
# Mengompilasi konfigurasi dan rute ke dalam cache berkecepatan tinggi
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

### 5.4. Pengelolaan Background Queue Worker (Redis)

```bash
cd backend

# 1. Jalankan queue worker di lingkungan pengembangan lokal
php artisan queue:work redis --tries=3 --timeout=3600

# 2. Restart worker (Wajib dipanggil setelah ada pembaruan kode Job agar memori ter-refresh)
php artisan queue:restart

# 3. Pantau daftar job yang gagal dieksekusi
php artisan queue:failed

# 4. Retry seluruh job yang gagal
php artisan queue:retry all

# 5. Bersihkan daftar failed jobs yang sudah tidak relevan
php artisan queue:flush
```

### 5.5. Frontend Build & Asset Compilation

```bash
# Dari root repositori SIMMACI

# 1. Install dependensi package
npm install

# 2. Jalankan development server lokal (Vite HMR)
npm run dev

# 3. Periksa kesalahan tipografi TypeScript tanpa menghasilkan output berkas
npx tsc -p tsconfig.app.json --noEmit

# 4. Jalankan linter ESLint
npm run lint

# 5. Jalankan kompilasi produksi (otomatis memicu scripts/generate-version.js via prebuild)
npm run build

# 6. Preview build produksi secara lokal
npm run preview
```

### 5.6. Operasional Docker & Containerization (Coolify Host)

```bash
# Perintah dieksekusi pada host server VPS Ubuntu

# 1. Periksa status seluruh container SIMMACI
docker compose -f docker-compose.coolify.yml ps

# 2. Pantau log real-time dari container backend dan queue worker
docker logs -f --tail=100 simmaci-backend
docker logs -f --tail=100 simmaci-queue

# 3. Restart layanan queue worker di Coolify
docker restart simmaci-queue

# 4. Eksekusi perintah Artisan langsung di dalam container backend
docker exec -it simmaci-backend php artisan optimize:clear
docker exec -it simmaci-backend php artisan migrate --force

# 5. Eksekusi backup database PostgreSQL lokal/offsite
bash scripts/backup-db-offsite.sh
```

---

## 6. PROTOKOL KEPATUHAN AGEN AI (AI AGENT OPERATIONAL DIRECTIVE)

Setiap Agen AI yang beroperasi dalam repositori ini diwajibkan mematuhi urutan kerja standar (*Standard Operating Procedure*):

1. **Investigasi Sebelum Mutasi:** Selalu baca dan pahami kode yang ada sebelum melakukan perubahan. Jangan pernah menebak relasi basis data atau format request tanpa memverifikasi Model, Form Request, dan Migrasi.
2. **Kepatuhan Terhadap Standard Date Parsing:** Setiap fitur yang memproses tanggal wajib menggunakan parser ketat bahasa Indonesia. Jangan pernah memperkenalkan format tanggal numerik bebas ke dalam alur impor Excel guru.
3. **Pemberian Tautan Berkas Presisi:** Dalam laporan atau penjelasan ke tim manusia, gunakan format markdown link GitHub dengan skema `file://` mengarah ke berkas atau baris spesifik.
4. **Verifikasi Hijau:** Jangan pernah menyatakan suatu pekerjaan selesai sebelum menjalankan automated test terkait dan memastikan *exit code* bernilai 0 (Green).

*Dokumen ini merupakan standar arsitektur resmi yang dilindungi oleh Pengurus Cabang LP Ma'arif NU Cilacap.*
