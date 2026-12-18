# TopUp Game — Portfolio & Engineering Handover

> **Status Proyek:** **`READY FOR PORTFOLIO DEMONSTRATION WITH LIMITATIONS`**
>
> Dokumen ini merupakan ringkasan arsitektur, engineering, keamanan, pengujian, serta panduan serah-terima (*handover*) proyek **TopUp Game** untuk keperluan presentasi portfolio, wawancara teknis, demonstrasi aplikasi, developer handover, dan evaluasi akademik.
>
> **Batasan Utama:** Proyek ini adalah aplikasi demonstrasi portfolio web-only menggunakan **Midtrans Snap Sandbox** dan **`MockTopUpProvider`** (simulasi fulfillment tanpa pengiriman item atau voucher nyata ke akun game). Proyek ini **bukan** layanan top-up produksi.

---

## Daftar Isi

- [1. Project Overview](#1-project-overview)
- [2. Problem Statement and Objectives](#2-problem-statement-and-objectives)
- [3. Technology Stack](#3-technology-stack)
- [4. System Architecture](#4-system-architecture)
- [5. Customer Features](#5-customer-features)
- [6. Admin Features](#6-admin-features)
- [7. Core Business Flow](#7-core-business-flow)
- [8. Payment and Fulfillment Architecture](#8-payment-and-fulfillment-architecture)
- [9. Security and Reliability Engineering](#9-security-and-reliability-engineering)
- [10. Database Design](#10-database-design)
- [11. Testing and CI/CD](#11-testing-and-cicd)
- [12. Deployment and Operational Readiness](#12-deployment-and-operational-readiness)
- [13. Key Engineering Challenges and Solutions](#13-key-engineering-challenges-and-solutions)
- [14. Project Achievements](#14-project-achievements)
- [15. Known Limitations](#15-known-limitations)
- [16. Future Development Roadmap](#16-future-development-roadmap)
- [17. Demonstration Guide](#17-demonstration-guide)
- [18. Technical Interview Talking Points](#18-technical-interview-talking-points)
- [19. Repository and Documentation References](#19-repository-and-documentation-references)
- [20. Final Project Status](#20-final-project-status)

---

## 1. Project Overview

**TopUp Game** adalah aplikasi web full-stack untuk pembelian produk top-up game dan voucher digital yang dirancang dengan pemisahan ketat antara pemrosesan pesanan, pembayaran, dan eksekusi fulfillment.

Proyek ini dibangun dalam **dua repository terpisah**:
- **`topup-game-backend`**: REST API berbasis **Laravel 12** (PHP 8.2+) yang mengelola autentikasi Sanctum, katalog, pembuatan order, integrasi Midtrans Snap Sandbox, webhook verification, asynchronous fulfillment queue, dan panel API Admin.
- **`topup-game-frontend`**: Aplikasi web **Next.js 16** (App Router, React 19, TypeScript) untuk storefront pelanggan dan Admin Panel (8 halaman).

**Target & Ruang Lingkup Portfolio:**
- **Status saat ini:** **`READY FOR PORTFOLIO DEMONSTRATION WITH LIMITATIONS`**.
- **Lingkup pembayaran:** **Midtrans Sandbox only** (`MIDTRANS_IS_PRODUCTION=false`), tanpa transaksi uang nyata.
- **Lingkup fulfillment:** **`MockTopUpProvider`** (`TOPUP_PROVIDER=mock`), mensimulasikan proses fulfillment secara lokal dan menampilkan transparansi `Simulasi Demo` di API maupun UI.
- **Posisi proyek:** Dibangun sebagai demonstrasi engineering dan portfolio — **bukan layanan top-up produksi**.

---

## 2. Problem Statement and Objectives

Dalam sistem transaksi digital (seperti top-up item game), implementasi CRUD sederhana gagal menghadapi skenario konkurensi dan integrasi gateway dunia nyata. Proyek ini dibangun untuk menjawab tantangan teknis berikut:

1. **Konsistensi Status Order, Payment, dan Fulfillment:** Status pembayaran lunas tidak selalu berarti item berhasil dikirim oleh provider; menggabungkan ketiganya ke satu kolom status menyebabkan inkonsistensi ketika fulfillment tertunda atau gagal.
2. **Duplikasi Transaksi dan Retry:** Pengguna dapat menekan tombol bayar berulang kali, sementara payment gateway dapat mengirim webhook yang sama berkali-kali (*retry mechanism*).
3. **Kegagalan atau Keterlambatan Webhook:** Tunnel lokal atau jaringan dapat terputus ketika webhook dikirim, sehingga dibutuhkan mekanisme rekonsiliasi terarah (`payments:reconcile`).
4. **Concurrent Payment Requests & Deadlock:** Permintaan pembuatan Snap token atau webhook paralel pada order yang sama rentan terhadap race condition jika penguncian baris database tidak memiliki urutan konsisten.
5. **Refund Saat Fulfillment Berlangsung:** Jika pembayaran mengalami refund tepat sebelum atau sesudah job worker memanggil provider, sistem tidak boleh mengeksekusi pengiriman ulang maupun menyembunyikan kebutuhan review.
6. **Provider Timeout dan Hasil Tidak Pasti:** Kegagalan jaringan setelah request keluar ke provider tidak dapat langsung divonis gagal karena transaksi berpotensi sudah masuk ke sistem vendor.

**Tujuan Engineering:**
- Memisahkan lifecycle transaksi (`Order`, `Payment`, `TopUpTransaction`) dengan transisi status tervalidasi dan global lock ordering `Order → Payment → TopUpTransaction`.
- Memastikan seluruh panggilan HTTP eksternal (Midtrans Snap API, inquiry provider, submission provider) berjalan **di luar DB transaction** agar lock database tetap singkat.
- Membangun abstraksi provider yang siap menerima adapter vendor nyata (disiapkan melalui fondasi IAK Sandbox terisolasi) tanpa mengubah logika inti orchestrator.

---

## 3. Technology Stack

Seluruh versi di bawah diverifikasi langsung dari `composer.json` dan `package.json`:

| Layer | Teknologi | Versi / Spesifikasi Aktual | Peran |
|---|---|---|---|
| **Backend Framework** | Laravel (`laravel/framework`) | `^12.0` (PHP `^8.2`) | REST API, queue, console commands, service layer |
| **Backend Auth** | Laravel Sanctum (`laravel/sanctum`) | `^4.0` | Token-based authentication (`Bearer` token) & guard admin |
| **Database** | PostgreSQL (`pgsql`) / SQLite | PostgreSQL (dev & integrasi), SQLite (`:memory:` CI) | Penyimpanan relasional, CHECK & partial unique index, queue DB |
| **Payment SDK** | `midtrans/midtrans-php` | `^2.6` | Pembuatan Snap token Sandbox & Get Status API (`MidtransSnapClient`) |
| **Backend QA** | Pest / PHPUnit / Laravel Pint | Pest `^3.8`, PHPUnit `^11.5.3`, Pint `^1.13` | Unit/feature test suite & code formatting |
| **Frontend Framework** | Next.js & React | Next.js `16.3.8`, React `19.2.8` | App Router UI, routing storefront & admin panel |
| **Frontend Language** | TypeScript | `^5` | Static type safety |
| **Styling & UI** | Tailwind CSS, `shadcn/ui`, Recharts | Tailwind `^4`, `@base-ui/react ^1.8.0`, `lucide-react ^1.52.0`, Recharts `^3.11.3` | Desain responsif & grafik analitik dashboard admin |
| **State & Data** | TanStack Query & Axios | TanStack Query `^5.104.1`, Axios `^1.20.0` | Server-state caching, smart polling, error normalization, abort signal |
| **Form & Validation** | React Hook Form & Zod | RHF `^7.89.0`, Zod `^4.6.5` (`@hookform/resolvers ^5.9.1`) | Validasi skema form customer dan admin |
| **Package Manager** | `pnpm` | `pnpm` (`package.json` frontend) | Dependency management frontend (CI: `pnpm` v10, Node.js 24) |

---

## 4. System Architecture

Arsitektur aplikasi memisahkan frontend web dan backend API secara penuh. Komunikasi dilakukan lewat REST API menggunakan **Sanctum Bearer token** yang disimpan di browser (`localStorage` key `'token'`), sehingga backend dapat bertindak sebagai sumber kebenaran tunggal (*single source of truth*).

```mermaid
flowchart LR
    U["Customer / Admin Browser"] --> FE["Next.js 16 Frontend"]
    FE -->|"REST API + Bearer Token"| BE["Laravel 12 API"]
    BE -->|"Locking & Persistence"| DB["PostgreSQL Database"]

    subgraph Payment ["Payment Flow (Midtrans Sandbox)"]
        BE -->|"Snap Token Request"| MT["Midtrans Snap Sandbox"]
        MT -->|"Webhook POST /api/webhooks/payment"| BE
    end

    subgraph Fulfillment ["Async Fulfillment Flow (Terpisah dari Payment)"]
        BE -->|"Dispatch on PAID"| Q["Database Queue (ProcessTopUp)"]
        Q -->|"ProviderInterface"| MP["MockTopUpProvider (Simulasi)"]
        MP -->|"Update Status"| TX["TopUpTransaction & Order"]
    end
```

**Poin Arsitektur Kunci:**
- **Pemisahan Payment dan Fulfillment:** Pembayaran (`Payment`) hanya mengonfirmasi dana masuk di Midtrans Sandbox. Pengiriman produk (`TopUpTransaction`) diproses terpisah secara asynchronous melalui queue `ProcessTopUp`.
- **Database-Driven Queue:** Job `ProcessTopUp` memakai `QUEUE_CONNECTION=database` agar tetap berjalan andal secara lokal tanpa ketergantungan broker terpisah saat demo.
- **Provider Abstraction:** `TopUpProviderManager` mengikat `TopUpProviderInterface` ke driver `mock` saat demo (`MockTopUpProvider` otomatis ditolak pada `APP_ENV=production`), sementara adapter `IakTopUpProvider` tersedia secara terisolasi dan belum dihubungkan ke orchestrator.

---

## 5. Customer Features

Antarmuka pelanggan mencakup **11 route Next.js** (`src/app/`) yang berinteraksi dengan endpoint pelanggan di `routes/api.php`:

- **Autentikasi & Profil (`/login`, `/register`, `/forgot-password`, `/reset-password`, `/profile`):** Registrasi, login, logout (menghapus active `PersonalAccessToken`), reset password, verifikasi email, edit profil, serta sinkronisasi token lintas tab via `AuthProvider`.
- **Katalog Game & Produk (`/`, `/games/[slug]`):** Daftar game aktif dengan filter **platform, genre, dan tag**, pencarian, serta detail produk per game berdasarkan tipe produk (`currency`, `membership`, `wallet_balance`) dengan 20 aset thumbnail `.webp` terverifikasi.
- **Input Akun Game & Checkout (`/checkout?game=<slug>&product=<id>`):** Pengisian `game_account_id` (dan `game_server_id` secara kondisional jika `games.requires_server_id = true`).
  - **Catatan Validasi Akun:** Endpoint `POST /api/games/{game}/validate-account` (`OrderService::validateGameAccount()`) masih bersifat **format-only / MVP stub** (menghasilkan username placeholder `Player_` + 4 karakter terakhir), **bukan** verifikasi live ke server publisher game.
- **Pembuatan Order & Pembayaran Snap Sandbox (`/payment/[orderId]`):** Pembuatan order (`POST /api/orders`) yang mengunci `product_name_snapshot` dan `price_snapshot`, dilanjutkan inisiasi Snap token (`POST /api/payments`) serta popup Midtrans Snap Sandbox (kunci `MidtransSandboxConfig` & validator frontend menolak penggunaan Production atau Server Key).
- **Riwayat, Detail Order, & Smart Polling (`/orders`, `/orders/[id]`):** Menampilkan pemisahan tegas antara **Status Pembayaran** (`payment_status`) dan **Status Top-Up** (`top_up_status`), timeline progres, serta penanganan edge case (*paid-but-failed*, *late settlement*, *refund after success*). Halaman status transisional menjalankan smart polling otomatis setiap **3 detik** dengan batas maksimum **2 menit** (`order-polling.ts`).
- **Transparansi Simulasi Demo:** Helper `isSimulatedTopUp()` memeriksa `is_simulated === true` secara ketat untuk menampilkan badge dan notifikasi **`Simulasi Demo`** hanya pada transaksi simulasi tanpa memunculkan false positive pada data historis maupun non-simulasi.

---

## 6. Admin Features

Panel Admin dilindungi oleh middleware backend `['auth:sanctum', 'admin', 'throttle:admin']` (`EnsureUserIsAdmin` menolak user non-admin dengan HTTP `403`, rate limiter `admin` membatasi 60 request/menit per user) serta guard client-side `RequireAdmin`.

| Fitur Admin | Route Frontend (`src/app/admin/`) | Endpoint Backend (`/api/admin/*`) | Kemampuan & Mode |
|---|---|---|---|
| **Dashboard Analytics** | `/admin` | `GET /dashboard` | Ringkasan order, pendapatan, antrean perlu rekonsiliasi, tren, aktivitas terbaru *(Read-Only)* |
| **Games Management** | `/admin/games` | `GET`, `POST`, `PUT`/`PATCH`, `PATCH .../status`, `DELETE` | CRUD game, toggle status aktif, proteksi hapus *(Full UI + API)* |
| **Products Management** | `/admin/products` | `GET`, `POST`, `PUT`/`PATCH`, `PATCH .../status`, `DELETE` | CRUD produk, `product_type`, `base_price`, toggle status *(Full UI + API)* |
| **Orders Monitoring** | `/admin/orders` | `GET /orders`, `GET /orders/{order}` | Pencarian, filter status/rekonsiliasi/tanggal, detail modal *(Strictly Read-Only)* |
| **Payments Monitoring** | `/admin/payments` | `GET /payments`, `GET /payments/{payment}` | Monitoring percobaan pembayaran Midtrans & alasan rekonsiliasi *(Strictly Read-Only)* |
| **Top-Up Monitoring** | `/admin/top-ups` | `GET /top-ups`, `GET /top-ups/{topUpTransaction}` | Monitoring eksekusi provider, `attempt_count`, metadata simulasi *(Strictly Read-Only)* |
| **Users Monitoring** | `/admin/users` | `GET /users`, `GET /users/{user}` | Daftar user, verifikasi email, jumlah order, total spending *(Strictly Read-Only)* |
| **Audit Logs** | `/admin/audit-logs` | `GET /audit-logs` | Jejak aksi admin (actor, aksi, target, before/after metadata) *(Strictly Read-Only)* |
| **Provider Mappings** | **Tidak ada UI frontend** | `GET`, `POST`, `PUT`/`PATCH`, `PATCH .../status` (`/provider-mappings*`) | Manajemen pemetaan SKU provider **(Backend API Only)**; mapping baru selalu dibuat `is_active = false` |

---

## 7. Core Business Flow

Alur end-to-end memisahkan transaksi menjadi tiga entitas inti:
- **`Order` (`orders`):** Barang yang dibeli customer beserta snapshot harga dan data akun tujuan.
- **`Payment` (`payments`):** Percobaan pembayaran Midtrans Snap beserta status gateway dan timestamp pembayaran.
- **`TopUpTransaction` (`top_up_transactions`):** Catatan eksekusi fulfillment ke provider top-up beserta `idempotency_key` dan status rekonsiliasi.

> **Prinsip Kritis:** **`PAID` tidak berarti fulfillment sudah `SUCCESS`.** Pembayaran yang berhasil dikonfirmasi webhook hanya mengubah `Payment` menjadi `paid` dan memicu job queue `ProcessTopUp`.

```mermaid
sequenceDiagram
    actor C as Customer
    participant FE as Next.js Frontend
    participant API as Laravel Backend
    participant MT as Midtrans Sandbox
    participant Q as ProcessTopUp Queue
    participant MP as MockTopUpProvider

    C->>FE: 1. Pilih game & produk
    C->>FE: 2. Isi User ID (+ Server ID) & validasi format
    FE->>API: 3. POST /api/orders (kunci price_snapshot)
    API-->>FE: Order created (status: pending)
    FE->>API: 4. POST /api/payments (minta Snap token)
    API->>MT: Buat transaksi Snap Sandbox
    MT-->>API: snap_token
    API-->>FE: snap_token
    C->>MT: 5. Selesaikan pembayaran di popup Snap Sandbox
    MT->>API: 6. POST /api/webhooks/payment (SHA-512)
    API->>API: 7. Verifikasi & update Payment = paid, Order = paid
    API->>Q: 8. Dispatch ProcessTopUp afterCommit()
    Q->>MP: 9. Eksekusi simulasi top-up (sleep 1s)
    MP-->>Q: Result (success / pending / failed + is_simulated)
    Q->>API: 10. Update TopUpTransaction & Order status
    FE-->>C: Polling menampilkan Status Pembayaran, Status Top-Up & Simulasi Demo
```

---

## 8. Payment and Fulfillment Architecture

Keandalan integrasi pembayaran dan fulfillment bertumpu pada pola berikut:

1. **Payment State Monotonicity (`PaymentStatus`):** Status internal `payments.status` dikunci menjadi `pending`, `paid`, `challenged`, `failed`, `cancelled`, `expired`, `refunded`. Aturan `PaymentStatus::canTransitionTo()` mencegah status terminal atau `paid` turun kembali ke status lebih rendah (kecuali transisi `paid → refunded`). Status mentah Midtrans (`settlement`, `capture`, `deny`, `cancel`, `expire`, `refund`) dipetakan melalui `PaymentStatus::fromMidtrans()` dan disimpan terpisah di `provider_status`.
2. **Active Payment Uniqueness & Snap Retry Idempotency:** Partial unique index `payments_one_active_per_order_unique` menjamin maksimal 1 pembayaran aktif (`pending`, `paid`, `challenged`) per order. `PaymentService::createPayment()` menggunakan kembali `snap_token` yang masih valid, mendeteksi permintaan yang masih *in-flight* (`requesting_snap`) atau *uncertain* (`snap_uncertain`), serta mengizinkan retry aman hanya untuk kasus pra-Snap yang gagal bersih (`isSafeToRetrySnapCreation()`).
3. **Global Lock Ordering & External Call Isolation:** Seluruh mutasi kritis (`PaymentService`, `PaymentWebhookService`, `ProcessTopUp`, `TopUpRecoveryService`) memperoleh row lock dengan urutan konsisten **`Order → Payment → TopUpTransaction`**. Pembuatan Snap token, pemanggilan `provider->process()`, dan `provider->inquireStatus()` selalu dijalankan **di luar DB transaction**.
4. **Job `ProcessTopUp` & Uncertain Outcome Handling:** Job menerapkan `ShouldQueue` dan `ShouldBeUnique` (`uniqueId() = (string) $order->id`, `uniqueFor = 300`, `$tries = 3`, `$timeout = 60`, `$backoff = [10, 30, 60]`). Sebelum memanggil provider, transaksi diklaim ke status `in_flight` dengan `submitted_at` terisi dan `reconciliation_required = true`.
   - `TopUpPreSubmissionException` / `TopUpProviderRejectedException` memfinalisasi status `failed` secara definitif.
   - Provider hasil `pending` atau exception non-definitif mengarahkan transaksi ke status **`reconciling`** dengan `reconciliation_required = true`, sehingga blind second submission dicegah.
5. **Safe Recovery (`TopUpRecoveryService` & `topups:recover`):** Hanya mengeksekusi retry atau status inquiry (`SupportsTopUpStatusInquiry`) pada order `PAID` yang memenuhi syarat ketat, melakukan re-check state di bawah lock setelah inquiry selesai, memvalidasi kesesuaian `provider_reference_id`, dan menolak transaksi `REFUNDED` atau status ambigu.
6. **Refund Race Protection:** `ProcessTopUp` memeriksa `PaymentStatus::REFUNDED` sebelum mengklaim job dan sesudah provider merespons; jika refund terjadi di tengah eksekusi sukses, flag `reconciliation_required = true` dicatat untuk audit manual.
7. **Provider Abstraction & Mock vs IAK Sandbox:** `TopUpProviderInterface`, `ProvidesTopUpIdentity`, dan `SupportsTopUpStatusInquiry` memisahkan orchestrator dari vendor. Saat ini hanya **`MockTopUpProvider`** yang aktif (mendukung mode `always_success`, `always_pending`, `always_failed`, `random`, serta menyematkan `is_simulated: true` & `environment: 'demo'`). Adapter **`IakTopUpProvider`** beserta callback inbox (`top_up_callback_logs`) dan tools discovery katalog IAK (`iak:price-list`, `iak:catalog-match`) telah dibangun secara terisolasi, **nonaktif secara default (`IAK_ENABLED=false`, `IAK_CALLBACK_ENABLED=false`), dan belum terhubung ke `TopUpProviderManager`**.

---

## 9. Security and Reliability Engineering

| Kontrol Keamanan / Keandalan | Status | Bukti Implementasi |
|---|---|---|
| **SHA-512 Webhook Signature Verification** | **Implemented & Verified** | `PaymentWebhookService::isValidSignature()` memakai `hash_equals()` terhadap SHA-512(`order_id + status_code + gross_amount + secret`) & `MidtransSandboxConfig`. |
| **Amount, Currency (`IDR`), & Reference Validation** | **Implemented & Verified** | `PaymentWebhookService::applyStatusPayload()` mencocokkan `gross_amount`, currency `IDR`, `midtrans_order_id`, dan `midtrans_transaction_id`. |
| **Webhook Payload Size Limit & Field Validation** | **Implemented & Verified** | `PaymentWebhookController::MAX_PAYLOAD_BYTES` (64 KB, HTTP `413`) + `hasRequiredFields()` (HTTP `422`). |
| **Payload Sanitization / Secret Redaction** | **Implemented & Verified** | `PaymentWebhookController::sanitizePayloadForLog()` meredaksi `signature_key`; `IakCallbackService::ALLOWED_PAYLOAD_FIELDS` menyaring field callback sebelum disimpan. |
| **Duplicate Payment Protection** | **Implemented & Verified** | Partial unique index `payments_one_active_per_order_unique`, `payments_order_attempt_unique`, dan pencatatan idempotent `payment_webhook_logs`. |
| **Global Lock Ordering (`Order → Payment → TopUpTransaction`)** | **Implemented & Verified** | Diterapkan konsisten di `PaymentService`, `PaymentWebhookService`, `ProcessTopUp`, dan `TopUpRecoveryService`. |
| **Refund Race Protection** | **Implemented & Verified** | Pengecekan `PaymentStatus::REFUNDED` di `PaymentService`, `ProcessTopUp`, dan `TopUpRecoveryService`. |
| **Snap Retry Safeguards** | **Implemented & Verified** | `hasValidSnapToken()`, `isSnapRequestInFlight()`, `isSnapRequestUncertain()`, `isSafeToRetrySnapCreation()`. |
| **Reconciliation Safeguards (`reconciling` / `reconciliation_required`)** | **Implemented & Verified** | `ProcessTopUp` memblokir claim ulang; `TopUpRecoveryService` melakukan inquiry + re-check state di bawah lock. |
| **IAK Callback IP Allowlist & Sandbox Host Guard** | **Implemented & Verified** | `IakSandboxConfig` memaksa host `https://prepaid.iak.dev`, allowlist IP wajib, `TRUSTED_PROXIES` fail-closed, dan nonaktif by default (`IAK_CALLBACK_ENABLED=false`). |
| **Admin Middleware** | **Implemented & Verified** | `EnsureUserIsAdmin` (`admin` alias di `bootstrap/app.php`) pada seluruh grup route `/api/admin/*`. |
| **Dedicated Rate Limiting** | **Implemented & Verified** | `AppServiceProvider::configureRateLimiting()`: `register` (5/m), `orders` (10/m), `payments` (10/m), `validate-account` (20/m), `webhooks` (120/m), `catalog` (60/m), `admin` (60/m), `profile` (30/m), `profile-password` (6/m), serta throttle login/password/email. |
| **Baseline HTTP Security Headers** | **Implemented & Verified** | `next.config.ts` & `src/lib/security-headers.ts` (`X-Content-Type-Options: nosniff`, `Referrer-Policy`, `X-Frame-Options: DENY`, `Permissions-Policy`) teruji unit test `security-headers.test.ts`. |
| **Content Security Policy (CSP)** | **Implemented — Partially Verified** | Header aktif masih **`Content-Security-Policy-Report-Only`** (**belum enforced**); uji kompatibilitas browser penuh pada alur Midtrans Snap belum selesai. |
| **Queue Worker Templates (Supervisor / systemd)** | **Implemented — Partially Verified** | Template tersedia pada `docs/deployment/`, belum diverifikasi pada server produksi Linux. |
| **Safe Batch Sweep & Automated Backup** | **Designed Only** | Desain di `SAFE_BATCH_SWEEP_DESIGN.md` & `DATABASE_BACKUP_RECOVERY.md`; belum ada runtime task atau cron aktif; restore drill PostgreSQL belum diverifikasi. |
| **Live Account Check, Live Vendor Top-Up, Voucher PIN/SN, Midtrans Production** | **Not Implemented** | Berada di luar ruang lingkup portfolio demonstrasi saat ini. |

---

## 10. Database Design

Struktur database dikelola oleh **20 file migration** (`database/migrations/`) yang membentuk **25 tabel total**:
- **16 Tabel Domain & Operasional:**
  - Inti: `users`, `games`, `products`, `orders`, `payments`, `top_up_transactions`
  - Taxonomy katalog: `platforms`, `genres`, `tags`, beserta tabel pivot `game_platform`, `game_genre`, `game_tag`
  - Audit, mapping, & log: `admin_audit_logs`, `product_provider_mappings`, `payment_webhook_logs`, `top_up_callback_logs`
- **9 Tabel Infrastruktur Framework (termasuk `migrations`):** `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `personal_access_tokens`, dan `migrations`.

**Constraint Integritas Utama:**
- **Referential Safety (`restrictOnDelete`):** Mencegah penghapusan paksa pada `orders.user_id`, `orders.product_id`, `admin_audit_logs.admin_user_id`, dan `product_provider_mappings.product_id`.
- **Unique & Partial Unique Constraints:** `users_email_lower_trim_unique` (`LOWER(TRIM(email))`), `payments_one_active_per_order_unique`, `payments_order_attempt_unique`, `top_up_transactions_order_id_unique`, `top_up_transactions_idempotency_key_unique`, dan `product_provider_mappings_product_provider_unique`.
- **Provider Mapping & Callback Inbox:** `product_provider_mappings` menyimpan SKU vendor & aturan akun terstruktur; `top_up_callback_logs` menyimpan event callback IAK terisolasi dengan `payload_fingerprint` (SHA-256) tanpa memodifikasi transaksi secara langsung.

Untuk diagram relasi dan rincian seluruh kolom/enum, lihat [Database ERD](erd.md).

---

## 11. Testing and CI/CD

Berikut adalah bukti pengujian yang terverifikasi pada audit Phase 9.6.1 (tanpa klaim *full code coverage* atau *full browser E2E*):

### Frontend (`topup-game-frontend`)
- **Eksekusi Audit Langsung (Phase 9.6.1):**
  - `pnpm exec tsc --noEmit`: **PASS** (`exit 0`).
  - `pnpm lint` (ESLint): **PASS** (`exit 0`).
  - Unit Tests (`node --experimental-strip-types --test` pada **12 test files** di `src/`): **`67` tests, `16` suites — `67` pass, `0` fail, `0` skipped**.
  - Production build (`pnpm build`): tidak dijalankan ulang selama audit read-only Phase 9.6.1.
- **GitHub Actions CI (`.github/workflows/ci.yml`):** Menjalankan `pnpm install --frozen-lockfile`, `pnpm exec next typegen`, `pnpm exec tsc --noEmit`, `pnpm lint`, 12 unit test suite `node --test`, dan `pnpm build`. Tidak mencakup React DOM rendering test maupun browser E2E test di CI.

### Backend (`topup-game-backend`)
- **Inventaris Test Suite:** **41 file test Pest** pada `tests/` dengan dua konfigurasi: SQLite in-memory (`phpunit.xml`) dan PostgreSQL lokal (`phpunit.pgsql.xml`).
- **Transparansi Audit Phase 9.6.1:** Eksekusi lokal `php vendor/bin/pest` dan `vendor/bin/pint` pada lingkungan sandbox Windows tidak dapat diselesaikan karena keterbatasan izin file/temp sandbox (`is_readable('vendor/autoload.php')` dan permission file handler Pint). Oleh karena itu, laporan ini tidak menyajikan angka pass/fail eksekusi lokal terbaru dan tidak menjumlahkan angka test antar-fase.
- **GitHub Actions CI ([`.github/workflows/ci.yml`](../.github/workflows/ci.yml)):** Menjalankan `composer validate --strict`, scoped Pint (`app/Services/Admin`, `app/Http/Controllers/Api/Admin`, `app/Http/Requests/Admin`, `app/Http/Resources/Admin`, `app/Providers/AppServiceProvider.php`, serta test terkait), dan `./vendor/bin/pest` menggunakan **SQLite in-memory**. CI backend tidak menjalankan job PostgreSQL maupun full-repository Pint.

### Browser Verification
- Sebagian halaman Admin Panel dan alur dasar telah diverifikasi secara visual pada fase-fase sebelumnya; namun pengujian browser visual/E2E lengkap untuk badge `Simulasi Demo` dan seluruh skenario interaktif Midtrans Snap belum selesai menyeluruh.

---

## 12. Deployment and Operational Readiness

Lingkungan saat ini dikonfigurasi untuk **demonstrasi lokal**, dengan fondasi dokumentasi operasional untuk deployment di masa mendatang:

- **Demo Setup Lokal:** Berjalan menggunakan `php artisan serve`, `php artisan queue:work database --tries=3 --sleep=3 --timeout=60`, `pnpm dev`, PostgreSQL lokal, dan opsional `ngrok` untuk webhook Midtrans Sandbox ([Demo Runbook](DEMO_RUNBOOK.md)).
- **Queue Worker Operations:** Mengacu pada `config/queue.php` (`retry_after = 90`) dan `ProcessTopUp` (`timeout = 60`, `tries = 3`); tersedia template Supervisor (`topup-game-worker.conf.example`) dan systemd (`topup-game-worker.service.example`) yang belum diverifikasi di server produksi Linux ([Queue Worker Operations](QUEUE_WORKER_OPERATIONS.md)).
- **Scheduler & Safe Batch Sweep:** `routes/console.php` belum mendaftarkan scheduled runtime task (`schedule:list` kosong terhadap job operasional), dan perintah batch sweep (`payments:reconcile-stale`, `topups:recover-stale`) baru berupa desain teknis ([Scheduler Operations](SCHEDULER_OPERATIONS.md), [Safe Batch Sweep Design](SAFE_BATCH_SWEEP_DESIGN.md)).
- **Backup & Recovery:** Prosedur `pg_dump -Fc`, kebijakan retensi, dan restore terisolasi sudah didokumentasikan, namun **automated backup belum aktif** dan **PostgreSQL restore drill belum diverifikasi** ([PostgreSQL Backup & Recovery Runbook](DATABASE_BACKUP_RECOVERY.md)).
- **CSP & Production Readiness:** CSP masih `Content-Security-Policy-Report-Only`; belum ada penyedia hosting yang dipilih dan **production deployment belum siap**.

---

## 13. Key Engineering Challenges and Solutions

### 1. Deadlock Prevention melalui Global Lock Ordering
- **Problem:** Akses paralel dari Snap payment initiation, webhook Midtrans, queue job, dan recovery command terhadap tabel `orders`, `payments`, dan `top_up_transactions` berisiko memicu deadlock bila urutan penguncian berbeda.
- **Engineering Approach:** Menstandarkan urutan lock tunggal di seluruh service layer dan memisahkan operasi jaringan ke luar transaksi database.
- **Implemented Solution:** Setiap transaksi kritis memperoleh `lockForUpdate()` secara berurutan **`Order → Payment → TopUpTransaction`**, sementara call ke Midtrans atau provider eksternal berjalan sebelum atau sesudah transaksi DB.
- **Remaining Limitation:** Pengujian beban tinggi (*high-concurrency stress testing*) dengan traffic produksi aktual belum dijalankan.

### 2. Payment Webhook Integrity & Idempotency
- **Problem:** Endpoint publik webhook rentan terhadap payload palsu, replay attack, manipulasi nominal, serta retry pengiriman berulang dari gateway.
- **Engineering Approach:** Mengkombinasikan validasi kriptografi, validasi domain transaksi, pencatatan append-only log, dan transisi status monotonik.
- **Implemented Solution:** `PaymentWebhookController` membatasi payload `64 KB`, menyimpan log tersanitasi (`signature_key` diredaksi) di `payment_webhook_logs`, lalu `PaymentWebhookService` memverifikasi SHA-512 via `hash_equals()`, mencocokkan currency `IDR`, nominal, dan ID transaksi, serta menerapkan transisi `PaymentStatus`.
- **Remaining Limitation:** Pengujian webhook masih pada Midtrans Sandbox + ngrok lokal/test suite, belum pada endpoint HTTPS produksi.

### 3. Idempotent Snap Retry & In-Flight Detection
- **Problem:** Klik ganda atau timeout saat membuat Snap token dapat memicu pembuatan multiple active `Payment` atau tagihan ganda untuk satu order.
- **Engineering Approach:** Memperkuat constraint database dan pelacakan lifecycle pra-Snap (`snap_requested_at`, `provider_status`).
- **Implemented Solution:** Partial unique index `payments_one_active_per_order_unique`, reuse `snap_token` yang belum kedaluwarsa, status `requesting_snap` / `snap_uncertain`, serta retry bersih hanya via `isSafeToRetrySnapCreation()`.
- **Remaining Limitation:** Penanganan request yang berstatus `snap_uncertain` tetap bergantung pada verifikasi status via webhook atau `payments:reconcile`.

### 4. Refund Race Protection
- **Problem:** Pembayaran dapat mengalami refund tepat saat job `ProcessTopUp` menunggu antrean atau sedang mengeksekusi request ke provider.
- **Engineering Approach:** Melakukan double-check status refund sebelum submit ke provider dan sesudah hasil provider diterima.
- **Implemented Solution:** `ProcessTopUp` memeriksa `PaymentStatus::REFUNDED` di dalam lock awal (membatalkan submission jika sudah refund) maupun saat finalisasi hasil provider (menandai `reconciliation_required = true` jika refund terjadi bersamaan dengan top-up sukses). `TopUpRecoveryService` juga menolak pemulihan order berstatus refund.
- **Remaining Limitation:** Penanganan sengketa finansial apabila vendor terlanjur sukses setelah refund tetap membutuhkan prosedur rekonsiliasi manual operator.

### 5. Uncertain Provider Outcome & Safe Reconciliation
- **Problem:** Ketika request provider mengalami timeout atau mengembalikan status tertunda (`pending`), retry otomatis secara langsung berisiko mengirim item dua kali ke user.
- **Engineering Approach:** Membedakan kegagalan definitif dari hasil meragukan, lalu mewajibkan status inquiry sebelum tindakan lanjutan.
- **Implemented Solution:** Exception pra-submit (`TopUpPreSubmissionException`) dan penolakan definitif (`TopUpProviderRejectedException`) langsung memfinalisasi `failed`, sedangkan error tidak pasti atau `pending` mengubah status menjadi **`reconciling`** dengan `reconciliation_required = true`. `TopUpRecoveryService` mendukung `SupportsTopUpStatusInquiry` beserta re-check state di bawah lock dan pencocokan `provider_reference_id`.
- **Remaining Limitation:** Uji inquiry terhadap vendor riil belum dilakukan karena `IakTopUpProvider` masih terisolasi dan nonaktif.

### 6. Cross-Tab Authentication & Cache Isolation
- **Problem:** Autentikasi Sanctum Bearer token di frontend berbasis `localStorage` berpotensi menimbulkan data stale lintas tab atau kebocoran cache React Query antar-user ketika berganti akun/logout.
- **Engineering Approach:** Memisahkan namespace query key privat vs publik serta menyinkronkan perubahan token browser secara reaktif.
- **Implemented Solution:** `AuthProvider` memantau `token-storage.ts` (key `'token'`, `StorageEvent` lintas tab) dengan `authEpochRef`, membatalkan query privat aktif (`cancelPrivateQueries`), dan menghapus cache privat (`removePrivateQueries`) pada login, logout, maupun HTTP `401`.
- **Remaining Limitation:** Token disimpan di `localStorage` (bukan `httpOnly` cookie), sehingga kebersihan origin terhadap XSS sangat bergantung pada input sanitization dan CSP yang kelak di-enforce.

### 7. Mock Provider Demo Transparency
- **Problem:** Simulasi demo yang selalu sukses berisiko disalahpahami oleh reviewer sebagai pengiriman produk atau kode voucher game sungguhan.
- **Engineering Approach:** Menyematkan metadata eksplisit di backend API tanpa memalsukan status transaksi historis atau non-mock.
- **Implemented Solution:** `MockTopUpProvider` menyertakan `is_simulated: true` dan `environment: 'demo'`; resource API (`OrderResource`, `AdminOrderResource`, `AdminTopUpResource`) meneruskannya secara terkontrol, dan frontend (`isSimulatedTopUp()`) menampilkan badge `Simulasi Demo` serta peringatan tanpa klaim PIN/SN Steam Wallet.
- **Remaining Limitation:** Verifikasi visual live browser khusus untuk seluruh variasi badge baru ini belum dijalankan menyeluruh.

---

## 14. Project Achievements

Seluruh pencapaian berikut merujuk pada commit aktual di branch `develop` (contoh hash representatif per kelompok, bukan daftar lengkap 84 backend / 45 frontend commits):

1. **Core Application:** Fondasi Laravel + Sanctum + katalog + order + UI Next.js (`1a8a4c4`, `77126a0`, `f7e1b91`, `9676fc9`, `174bfa0`, `8d1e495`), taxonomy katalog & 20 thumbnail resmi (`473df1d`, `1081672`, `053cc2e`), serta 8 modul Admin Panel (`b4fe207`, `c9e7084`, `58876ee`, `760a658`, `7ba6481`).
2. **Payment Integrity:** Integrasi Midtrans Snap Sandbox & webhook (`63b15ee`), hardening Snap retry idempotency & deadlock (`d963e4c`, `70b194b`, `47c5f60`), refund & late-settlement guard (`3895900`, `b66e075`, `9a91810`), dan validasi key Sandbox (`10645d9`, `f063303`).
3. **Top-Up Fulfillment Reliability:** Asynchronous queue `MockTopUpProvider` & deterministic modes (`0f64850`, `4d84cf5`), safe recovery `TopUpRecoveryService` (`472349e`), refund race protection (`7d6bb6d`, `595fe6f`), dan demo transparency metadata (`3887d5a`, `fd62379`).
4. **Security Hardening:** Validasi email case-insensitive (`ad70d72`), `TRUSTED_PROXIES` (`de0e074`), webhook redaction (`ed48e3b`), CLI admin guard (`83c2cf9`), rate limiting API (`1faee4f`), optimasi query/index Admin (`c3ab940`, `847b8ba`, `611030d`), dan security headers + CSP Report-Only (`bdaf7a9`).
5. **Provider Abstraction & IAK Sandbox:** Hardening kontrak provider & inquiry (`9397ad2`), adapter terisolasi `IakTopUpProvider` (`0b8ed46`), callback event inbox aman (`101edfb`), serta price-list discovery & dry-run catalog matcher (`2c8ff78`, `dd7e9f9`, `2dde2a9`).
6. **Admin Provider Mapping:** Schema, service, form validation, audit logging, dan API backend `product_provider_mappings` (`3aa779e`, `1bbc671`).
7. **CI/CD:** Workflow GitHub Actions validation untuk backend (`b549857`) dan frontend (`be4aec0`, `c9f4fb9`).
8. **Deployment Readiness:** Dokumentasi dan template Supervisor/systemd, Scheduler Operations, Safe Batch Sweep Design, serta PostgreSQL Backup & Recovery Runbook (`3cf2f59`, `74a53d7`).
9. **Documentation & Handover:** Penyusunan README baru, Demo Runbook, penyelarasan ERD 20 migration, dokumentasi historis MVP, dan dokumen handover ini (`e499c59`, `b68bef9`, `3a89ede`, `e43a47e`, `dc1b87f`, `6383c0b`).

---

## 15. Known Limitations

1. **Midtrans Sandbox only** — seluruh transaksi pembayaran hanya berjalan pada lingkungan Sandbox Midtrans.
2. **Mock fulfillment only** — `MockTopUpProvider` tidak mengirim diamond, item, atau saldo ke akun game asli.
3. **IAK adapter & callback inbox disabled** — `IAK_ENABLED=false`, `IAK_CALLBACK_ENABLED=false`, dan belum terhubung ke fulfillment orchestrator.
4. **Live vendor SKU belum diverifikasi** — 130 produk katalog belum diverifikasi terhadap output Price List Sandbox live IAK karena ketiadaan kredensial.
5. **Game account validation masih stub** — `OrderService::validateGameAccount()` hanya validasi format dan username placeholder.
6. **Steam Wallet tanpa secure PIN/SN delivery** — produk voucher tidak menghasilkan atau mengirim kode voucher nyata.
7. **Admin Provider Mapping belum memiliki frontend UI** — manajemen baru tersedia lewat backend API `/api/admin/provider-mappings`.
8. **Scheduler & batch sweep belum aktif** — `routes/console.php` tidak mendefinisikan job terjadwal dan batch sweep baru berupa desain.
9. **Automated backup belum aktif** — belum ada jadwal cron backup otomatis.
10. **PostgreSQL restore drill belum dilakukan** — prosedur terdokumentasi tetapi belum diuji eksekusi ke server database terpisah.
11. **CSP masih `Content-Security-Policy-Report-Only`** — belum diaktifkan ke mode enforcing.
12. **Browser visual/E2E verification belum menyeluruh** — tidak semua halaman & skenario Midtrans Snap + badge `Simulasi Demo` telah diuji E2E browser penuh.
13. **Production deployment belum siap** — membutuhkan penyelesaian seluruh prasyarat P0 di bawah sebelum go-live.

---

## 16. Future Development Roadmap

Seluruh item di bawah berstatus **belum diimplementasikan** dan disusun sesuai prioritas:

- **P0 — Production Readiness (Wajib Sebelum Go-Live):**
  - Pengadaan kredensial vendor resmi dan verifikasi live SKU katalog produk.
  - Integrasi adapter provider nyata ke `TopUpProviderManager` dan orchestrator fulfillment.
  - Perancangan & implementasi secure voucher storage dan pengiriman PIN/SN terenkripsi (untuk produk seperti Steam Wallet).
  - Transisi Midtrans ke mode Production (`MIDTRANS_IS_PRODUCTION=true`, key Production, webhook HTTPS produksi, dan `TRUSTED_PROXIES` ketat).
  - Implementasi live game account validation melalui API provider atau publisher resmi.
  - Pengaturan automated PostgreSQL backup dan eksekusi isolated PostgreSQL restore drill.
- **P1 — Operational Reliability:**
  - Implementasi safe batch sweep commands (`payments:reconcile-stale`, `topups:recover-stale`) sesuai spesifikasi desain.
  - Aktivasi Laravel Scheduler pada host server (`schedule:run`).
  - Verifikasi operasional template Supervisor/systemd di server Linux target.
  - Pengujian kompatibilitas browser lengkap dan transisi CSP dari `Report-Only` ke mode enforcing.
- **P2 — Quality & Product Expansion:**
  - Pembangunan halaman UI Admin untuk manajemen `provider-mappings`.
  - Penambahan automated browser E2E test suite (mis. untuk checkout, Snap flow, dan admin).
  - Penambahan job pengujian PostgreSQL pada GitHub Actions CI backend.
  - Pemberlakuan Laravel Pint untuk seluruh direktori source code backend.

---

## 17. Demonstration Guide

Ringkasan cepat menjalankan demonstrasi end-to-end secara lokal:

1. **Jalankan Backend API (Terminal 1):** Pastikan PostgreSQL aktif, `.env` mengarah ke Midtrans Sandbox dengan `TOPUP_PROVIDER=mock`, `IAK_ENABLED=false`, lalu jalankan `php artisan serve`.
2. **Jalankan Queue Worker (Terminal 2):** Jalankan `php artisan queue:work database --tries=3 --sleep=3 --timeout=60` agar job `ProcessTopUp` dieksekusi.
3. **Jalankan Frontend (Terminal 3):** Pastikan `.env.local` menunjuk ke API lokal dan Sandbox Client Key, lalu jalankan `pnpm dev`.
4. **Siapkan Akun & Tunnel:** Buat admin lokal via `php artisan app:create-admin` (khusus `APP_ENV=local`) dan jalankan `ngrok` ke `POST /api/webhooks/payment` pada dashboard Midtrans Sandbox (atau gunakan `payments:reconcile` bila offline).
5. **Jalankan Skenario Customer:** Registrasi/login, pilih game & produk, isi ID akun, submit order (`/checkout`), lalu selesaikan pembayaran simulasi di popup Midtrans Snap Sandbox (`/payment/[orderId]`).
6. **Amati Status & Transparansi Simulasi:** Pantau pembaruan status terpisah antara **Order**, **Payment**, dan **TopUpTransaction** di `/orders/[id]` dan panel `/admin`, serta tunjukkan badge **`Simulasi Demo`** sebagai transparansi bahwa proses menggunakan `MockTopUpProvider`.

Untuk panduan langkah demi langkah, setup variabel environment, dan troubleshooting lengkap, ikuti [Complete Demo Runbook](DEMO_RUNBOOK.md).

---

## 18. Technical Interview Talking Points

1. **Mengapa status `PAID` tidak langsung dianggap `SUCCESS`?**
   Karena `PAID` hanya mengonfirmasi penyelesaian pembayaran di Midtrans. Pengiriman item top-up dilakukan oleh proses lain (`ProcessTopUp` via `TopUpProviderInterface`) yang dapat mengalami antrean tertahan, timeout provider, penolakan SKU, atau refund bersamaan. Memisahkan keduanya mencegah false positive ke customer.

2. **Bagaimana sistem mencegah duplicate payment pada satu order?**
   Melalui tiga lapis pertahanan: partial unique index `payments_one_active_per_order_unique` pada PostgreSQL/SQLite (`WHERE status IN ('pending', 'paid', 'challenged')`), pengecekan `PaymentService::createPayment()` dengan `lockForUpdate()` yang me-reuse `snap_token` valid, serta penolakan pembuatan pembayaran baru bila order sudah lunas atau sedang *in-flight*.

3. **Mengapa global lock ordering (`Order → Payment → TopUpTransaction`) penting?**
   Jika satu transaksi mengunci `Payment` lalu `Order` sementara transaksi lain mengunci `Order` lalu `Payment`, database dapat mengalami deadlock. Dengan memaksa seluruh service (`PaymentService`, `PaymentWebhookService`, `ProcessTopUp`, `TopUpRecoveryService`) mengambil `lockForUpdate()` dalam urutan yang selalu sama, risiko deadlock antar-worker dan webhook dapat dieliminasi.

4. **Bagaimana menangani provider timeout atau hasil yang tidak pasti?**
   Job `ProcessTopUp` menandai transaksi `in_flight` sebelum request keluar, dan bila terjadi exception tak terduga atau hasil `pending`, statusnya dipindah ke **`reconciling`** dengan `reconciliation_required = true`. Sistem melarang blind retry (`process()` kedua) dan mengarahkan resolusi melalui status inquiry (`SupportsTopUpStatusInquiry`) via `TopUpRecoveryService`.

5. **Mengapa panggilan eksternal provider dan Midtrans selalu dilakukan di luar DB transaction?**
   Menahan `lockForUpdate()` selama panggilan HTTP eksternal (yang bisa memakan waktu detik hingga timeout 30–60 detik) akan memblokir koneksi database dan query lain. Karena itu sistem hanya memegang transaksi DB singkat untuk fase *claim/state check*, melepaskan lock selama call HTTP, lalu membuka transaksi DB baru dengan re-check state untuk finalisasi.

6. **Bagaimana mencegah fulfillment berjalan setelah pembayaran di-refund?**
   `ProcessTopUp` memblokir klaim job jika ditemukan record `Payment` berstatus `REFUNDED`, dan memeriksa ulang kondisi refund setelah call provider selesai (menandai `reconciliation_required = true` jika refund masuk bersamaan). `TopUpRecoveryService` juga menolak order yang pembayarannya sudah di-refund.

7. **Apa perbedaan `payments:reconcile` (`reconciliation`) dengan retry (`topups:recover`)?**
   `payments:reconcile` menyinkronkan status `Payment` lokal terhadap Midtrans Get Status API (misalnya akibat webhook hilang/terputus) tanpa mengulang pembayaran. `topups:recover` memulihkan `TopUpTransaction` pada order yang pembayarannya sudah `PAID` secara idempotent dan sengaja menolak transaksi berstatus ambigu/`reconciliation_required = true`.

8. **Mengapa fulfillment top-up dijalankan secara asynchronous melalui Queue?**
   Eksekusi ke provider top-up memiliki latensi jaringan dan risiko retry; menaruhnya di synchronous HTTP handler atau di dalam webhook Midtrans akan membuat response lambat, rawan timeout di gateway, dan menghalangi isolasi kegagalan. Queue worker dengan `ShouldBeUnique` menjaga webhook tetap cepat dan idempotent.

9. **Mengapa IAK Sandbox belum diaktifkan sebagai provider aktif pada demo?**
   Integrasi vendor nyata memerlukan kredensial terverifikasi, pencocokan live 130 SKU katalog terhadap Price List Sandbox IAK, serta implementasi secure delivery untuk produk voucher seperti Steam Wallet. Menyimpannya dalam kondisi terisolasi dan nonaktif menjaga demo tetap andal, aman, dan jujur tanpa mengorbankan kesiapan arsitektur.

10. **Apa saja yang wajib diselesaikan sebelum aplikasi ini siap untuk production deployment?**
    Minimal mencakup seluruh item **P0**: verifikasi live SKU & aktivasi provider nyata, secure PIN/SN delivery untuk voucher, aktivasi Midtrans Production + validasi HTTPS webhook, live game account validation, automated PostgreSQL backup + isolated restore drill yang terverifikasi, serta pengetatan CSP ke mode enforcing dan uji browser penuh.

---

## 19. Repository and Documentation References

### Backend Repository (`topup-game-backend`)
Path workspace: `topup-game-backend/` (branch `develop`)

- [Project README & Setup Guide](../README.md)
- [Demo & Operational Runbook](DEMO_RUNBOOK.md)
- [Database ERD (20 Migration, 25 Tabel)](erd.md)
- [Queue Worker Operations](QUEUE_WORKER_OPERATIONS.md)
- [Scheduler Operations](SCHEDULER_OPERATIONS.md)
- [Safe Batch Sweep Design](SAFE_BATCH_SWEEP_DESIGN.md)
- [PostgreSQL Backup & Recovery Runbook](DATABASE_BACKUP_RECOVERY.md)
- [Supervisor Worker Template](deployment/supervisor/topup-game-worker.conf.example)
- [systemd Worker Template](deployment/systemd/topup-game-worker.service.example)
- [Historical MVP Requirements](requirement.md)
- [Historical & Aligned User Flow](userflow.md)

### Frontend Repository (`topup-game-frontend`)
Path workspace: `topup-game-frontend/` (branch `develop`, repository terpisah):
- `topup-game-frontend/README.md` — Ringkasan stack Next.js 16, arsitektur feature-based, instalasi lokal, daftar 19 route, CI workflow, dan keterbatasan frontend.
- `topup-game-frontend/docs/frontend-requirements.md` — Spesifikasi historis MVP frontend beserta *Current Implementation Alignment* (`/checkout`, 8 halaman Admin, polling 3 detik/2 menit, Sanctum `localStorage` token, `is_simulated`, CSP Report-Only).
- `topup-game-frontend/docs/design.md` — Panduan desain UI/UX, copywriting, dan batasan visual.
- `topup-game-frontend/public/images/games/SOURCES.md` — Atribusi sumber resmi 20 aset thumbnail katalog `.webp`.

---

## 20. Final Project Status

**`READY FOR PORTFOLIO DEMONSTRATION WITH LIMITATIONS`**

- **Siap untuk Demonstrasi Portfolio:** Seluruh alur end-to-end dari katalog, checkout, pembayaran **Midtrans Snap Sandbox**, webhook verification, asynchronous fulfillment via **`MockTopUpProvider`**, transparansi **`Simulasi Demo`**, hingga **8 halaman Admin Panel** berjalan utuh secara lokal dengan kontrol concurrency dan auditabilitas yang jelas.
- **Bukan Layanan Produksi:** Aplikasi tidak memproses pembayaran uang asli dan tidak mengirimkan item atau kode voucher ke akun game nyata.
- **Transparansi Presentasi:** Seluruh keterbatasan pada **Bagian 15** wajib disampaikan secara terbuka saat presentasi, wawancara teknis, maupun evaluasi proyek.
