# GAMEVO STORE (TopUp Game) — Backend API

> **Status Proyek:** **`READY FOR PORTFOLIO DEMONSTRATION WITH LIMITATIONS`**
>
> Backend ini dirancang untuk demonstrasi portfolio end-to-end **GAMEVO STORE (TopUp Game)** menggunakan **Midtrans Snap Sandbox** dan **`MockTopUpProvider`**. Proyek ini **belum siap produksi** untuk transaksi nyata dengan vendor eksternal.

REST API backend untuk platform **GAMEVO STORE (TopUp Game)** berbasis **Laravel 12** (PHP 8.2+), **PostgreSQL**, dan **Laravel Sanctum** dengan fokus pada keandalan alur transaksi (`Order → Payment → Top-Up Transaction`), integritas pembayaran webhook, kedaluwarsa & pembatalan order yang aman, verifikasi email terantre, serta keamanan concurrency dan recovery.

---

## Daftar Isi

- [A. Ringkasan Proyek](#a-ringkasan-proyek)
- [B. Arsitektur Sistem](#b-arsitektur-sistem)
- [C. Stack Teknologi](#c-stack-teknologi)
- [D. Instalasi Lokal](#d-instalasi-lokal)
- [E. Konfigurasi Demo Portfolio](#e-konfigurasi-demo-portfolio)
- [F. Alur Demo & Transparansi Simulasi](#f-alur-demo--transparansi-simulasi)
- [G. Ringkasan API & Artisan Commands](#g-ringkasan-api--artisan-commands)
- [H. Queue & Operasional](#h-queue--operasional)
- [I. Testing & CI](#i-testing--ci)
- [J. Keterbatasan yang Diketahui](#j-keterbatasan-yang-diketahui)
- [K. Indeks Dokumentasi](#k-indeks-dokumentasi)

---

## A. Ringkasan Proyek

- **Aplikasi:** REST API backend untuk pembelian voucher/top-up item digital game (Customer storefront + Admin Panel).
- **Framework:** Laravel 12 (`^12.0`) dengan PHP `^8.2`.
- **Database:** PostgreSQL (pengembangan & pengujian integrasi) serta SQLite in-memory (CI default).
- **Autentikasi:** Token-based authentication melalui **Laravel Sanctum** (`auth:sanctum`) dan role-based guard (`admin`) untuk endpoint administratif.
- **Pembayaran:** **Midtrans Snap Sandbox** (`midtrans/midtrans-php`) dengan verifikasi webhook SHA-512, validasi nominal & identitas transaksi, status monotonicity, dan proteksi refund.
- **Fulfillment Demo:** **`MockTopUpProvider`** untuk mensimulasikan eksekusi top-up secara asynchronous via Laravel Queue tanpa melakukan HTTP request ke vendor eksternal.

---

## B. Arsitektur Sistem

Backend memisahkan siklus hidup transaksi menjadi tiga entitas inti agar status pembayaran dan pemrosesan item tidak pernah tercampur:

| Entitas | Peran | Status Utama |
| --- | --- | --- |
| **Order** (`orders`) | Barang/produk yang dibeli pengguna beserta snapshot harga (`price_snapshot`), nama (`product_name_snapshot`), `expires_at`, dan info pembatalan (`cancelled_at`, `cancellation_reason`). | `pending`, `paid`, `processing`, `success`, `failed`, `expired`, `cancelled` |
| **Payment** (`payments`) | Percobaan pembayaran Midtrans Snap beserta log audit (`payment_webhook_logs`), signature, nominal, dan `snap_session_expires_at`. | `pending`, `paid`, `challenged`, `failed`, `cancelled`, `expired`, `refunded` |
| **Top-Up Transaction** (`top_up_transactions`) | Status fulfillment ke provider top-up beserta `idempotency_key`, `attempt_count`, dan flag `reconciliation_required`. | `pending`, `in_flight`, `reconciling`, `success`, `failed` |

> **Prinsip Kritis:** Pembayaran berstatus `PAID` **tidak otomatis** berarti top-up `SUCCESS`. Jika payment `PAID`, job `ProcessTopUp` tetap harus melewati lock ordering **`Order → Payment → TopUpTransaction`**, pemeriksaan refund guard, serta pelaporan hasil provider sebelum order dinyatakan `success`.

Komponen arsitektur utama di `app/`:
- **Customer & Public API:** Katalog game (`GameController`), produk (`ProductController`), caching opsi filter katalog publik (`CatalogQueryService::getActiveFilterOptions()`, TTL 300 detik + invalidasi after-commit), validasi format akun & pembuatan/pembatalan order (`OrderController`, `OrderService`), inisiasi Snap Sandbox (`PaymentController`, `PaymentService`), dan handler webhook (`PaymentWebhookController`, `PaymentWebhookService`).
- **Queued Email Verification & CORS Rate-Limit Header:** Model `User` mengimplementasikan `MustVerifyEmail` dengan `VerifyEmailQueuedNotification` (`ShouldQueue`, `ShouldQueueAfterCommit`), meneruskan signed verification URL ke frontend `/verify-email` tanpa butuh Bearer token saat verifikasi, mereset `email_verified_at` ketika email profil berubah, serta mengekspos header `Retry-After` melalui `config/cors.php`.
- **Order Expiration, Cancellation & Late Settlement Safety:** Kebijakan di `config/orders.php` (`ORDER_PAYMENT_EXPIRY_MINUTES`, `snap_session_expires_at`, `ORDER_SNAP_REUSE_BUFFER_SECONDS`, `ORDER_EXPIRE_SNAP_GRACE_SECONDS`) menjaga agar order hanya kedaluwarsa setelah batas waktu lokal maupun sesi eksternal Snap aman, memblokir pembatalan manual (`POST /api/orders/{order}/cancel`) bila ada percobaan pembayaran yang memblokir, dan menandai `late_settlement_requires_review` secara persisten jika settlement masuk terlambat tanpa memicu fulfillment otomatis.
- **Admin API (`/api/admin/*`):** Dashboard analytics, manajemen Game & Product (beserta invalidasi cache filter katalog), manajemen Provider Mapping, monitoring Orders/Payments/Top-Ups (read-only), Users (read-only), dan Audit Logs (`AdminAuditLog`).
- **Provider Abstraction:** `TopUpProviderInterface`, `ProvidesTopUpIdentity`, `SupportsTopUpStatusInquiry`, dan `TopUpProviderManager` (hanya driver `mock` yang terhubung; `mock` diblokir otomatis pada `APP_ENV=production`).
- **IAK Sandbox Integration Readiness (Isolated / Inactive):** `IakSandboxConfig`, `IakClient`, `IakTopUpProvider`, `IakPriceListSnapshotExporter`, `IakCatalogMatcher`, dan `IakCallbackController` tersedia sebagai persiapan integrasi vendor masa depan, **belum terhubung** ke `TopUpProviderManager` / `ProcessTopUp`, dan endpoint callback IAK dinonaktifkan secara default.

---

## C. Stack Teknologi

Terverifikasi dari [`composer.json`](composer.json) dan konfigurasi proyek:

| Komponen | Teknologi / Versi |
| --- | --- |
| Bahasa | PHP `^8.2` |
| Framework | Laravel `^12.0` |
| Autentikasi | Laravel Sanctum `^4.0` |
| Payment SDK | `midtrans/midtrans-php` `^2.6` (Sandbox only) |
| Database | PostgreSQL (`pgsql`), SQLite in-memory untuk CI (`phpunit.xml`) |
| Queue | Laravel Queue (`database` driver, tabel `jobs` & `failed_jobs`) |
| Testing | Pest `^3.8` (`pestphp/pest-plugin-laravel ^3.2`), PHPUnit `^11.5.3` |
| Code Style | Laravel Pint `^1.13` |

---

## D. Instalasi Lokal

1. **Clone repository:**
   ```bash
   git clone <repository-url> topup-game-backend
   cd topup-game-backend
   ```
2. **Install dependency PHP:**
   ```bash
   composer install
   ```
3. **Salin template environment dan generate application key:**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
4. **Konfigurasi PostgreSQL lokal pada `.env`:**
   Pastikan database PostgreSQL (default `topup_game`) sudah dibuat, lalu sesuaikan `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, dan `DB_PASSWORD`.
5. **Jalankan migrasi dan seeder katalog awal:**
   ```bash
   php artisan migrate
   php artisan db:seed
   ```
   *(Opsional untuk membuat akun admin pertama di environment `local`: `php artisan app:create-admin`.)*
6. **Konfigurasi Midtrans Sandbox pada `.env`:**
   Isi `MIDTRANS_SERVER_KEY` dan `MIDTRANS_CLIENT_KEY` menggunakan kredensial **Midtrans Sandbox** milik Anda sendiri, dengan `MIDTRANS_IS_PRODUCTION=false`. **Jangan pernah** menyimpan atau melakukan commit kredensial ke Git.
7. **Jalankan API server (Terminal 1):**
   ```bash
   php artisan serve --host=127.0.0.1 --port=8000
   ```
8. **Jalankan Queue Worker untuk fulfillment (Terminal 2):**
   ```bash
   php artisan queue:work database --tries=3 --sleep=3 --timeout=60
   ```
   *(Jika ingin menerima webhook Midtrans Sandbox langsung ke mesin lokal via tunnel seperti ngrok, lihat panduan `TRUSTED_PROXIES` pada [Demo Runbook](docs/DEMO_RUNBOOK.md).)*

---

## E. Konfigurasi Demo Portfolio

Konfigurasi yang direkomendasikan di `.env` lokal untuk menjalankan portfolio demo (sesuai [`config/services.php`](config/services.php) dan [`.env.example`](.env.example)):

```dotenv
APP_ENV=local
APP_URL=http://127.0.0.1:8000
FRONTEND_URL=http://localhost:3000
CORS_ALLOWED_ORIGINS=http://localhost:3000
MIDTRANS_IS_PRODUCTION=false
ORDER_PAYMENT_EXPIRY_MINUTES=15
ORDER_EXPIRE_BATCH_SIZE=100
ORDER_SNAP_MIN_DURATION_MINUTES=5
ORDER_SNAP_REUSE_BUFFER_SECONDS=60
ORDER_EXPIRE_SNAP_GRACE_SECONDS=120
TOPUP_PROVIDER=mock
TOPUP_MOCK_MODE=always_success
IAK_ENABLED=false
IAK_IS_PRODUCTION=false
IAK_BASE_URL=https://prepaid.iak.dev
IAK_CALLBACK_ENABLED=false
QUEUE_CONNECTION=database
```

- **Midtrans Sandbox:** Tetap memerlukan `MIDTRANS_SERVER_KEY` dan `MIDTRANS_CLIENT_KEY` Sandbox yang valid agar pembuatan Snap token dan verifikasi webhook berfungsi.
- **Email Verification & Mailpit Lokal (Opsional):** Secara default `.env.example` menggunakan `MAIL_MAILER=log`. Untuk menguji pengiriman email verifikasi nyata secara lokal, gunakan Mailpit (`MAIL_MAILER=smtp`, `MAIL_HOST=127.0.0.1`, `MAIL_PORT=1025`, Web UI `http://localhost:8025`) dan pastikan `APP_URL` sama persis dengan alamat backend agar signed URL valid.
- **Order Expiration & Snap Grace Policy:** Variabel `ORDER_*` mengatur batas waktu order belum dibayar (`15` menit default, minimum clamp `5` menit sesuai `ORDER_SNAP_MIN_DURATION_MINUTES`), buffer reuse Snap (`60` detik), dan masa tenggang setelah sesi Snap berakhir (`120` detik) sebelum `orders:expire-unpaid` menutup order.
- **Mock Provider:** `TOPUP_MOCK_MODE` mendukung `always_success`, `always_pending`, `always_failed`, dan `random` (disarankan `always_success` untuk demo). `TopUpProviderManager` dan `MockTopUpProvider` menolak eksekusi apabila `APP_ENV=production`.
- **IAK Isolation:** Membiarkan `IAK_ENABLED=false` dan `IAK_IS_PRODUCTION=false` memastikan demo berjalan 100% tanpa akun, KTP, deposit, atau kredensial vendor eksternal.

---

## F. Alur Demo & Transparansi Simulasi

1. Customer mendaftar atau login (`/api/auth/register` / `/api/auth/login`) dan menerima token Sanctum.
2. Customer menelusuri daftar game (`/api/games`) dan produk (`/api/games/{slug}` atau `/api/products`).
3. Customer mengisi `game_account_id` (serta `game_server_id` jika `requires_server_id = true`) lalu memanggil validasi akun (`/api/games/{game}/validate-account`).
4. Customer membuat order (`/api/orders`); backend menyimpan `product_name_snapshot` dan `price_snapshot`.
5. Customer menginisiasi pembayaran (`/api/payments`) untuk memperoleh `snap_token` Midtrans Sandbox dan menyelesaikan pembayaran di simulator/popup Midtrans.
6. Midtrans mengirim notifikasi ke `POST /api/webhooks/payment`. Setelah verifikasi signature SHA-512, `currency`, nominal, dan identitas, `PaymentWebhookService` memperbarui status ke `paid` dan melempar `ProcessTopUp::dispatch($order)->afterCommit()`.
7. Queue worker mengeksekusi `ProcessTopUp`, memanggil `MockTopUpProvider::process()`, dan menghasilkan status simulasi (`success`, `pending`/`reconciling`, atau `failed`).
8. API `OrderResource`, `AdminOrderResource` (`top_up_transaction`), dan `AdminTopUpResource` mengembalikan metadata `is_simulated: true` dan `environment: "demo"` (tanpa membocorkan `response_payload` ke customer).
9. Frontend menampilkan badge **`Simulasi Demo`** hanya bila `is_simulated === true`, dan menegaskan bahwa **tidak ada produk atau kode voucher PIN/SN nyata** yang dikirim melalui provider eksternal.

---

## G. Ringkasan API & Artisan Commands

Seluruh rute API terdaftar pada [`routes/api.php`](routes/api.php):

### 1. Endpoint API Utama

| Kategori | Prefix / Endpoint Utama | Keterangan |
| --- | --- | --- |
| **Auth & Verifikasi** | `POST /api/auth/{register,login,logout,forgot-password,reset-password}`, `GET /api/email/verify/{id}/{hash}`, `POST /api/email/resend` | Sanctum auth, rate-limited |
| **Profil Customer** | `GET /api/me`, `PUT /api/profile`, `PUT /api/profile/password` | Dilindungi `auth:sanctum` |
| **Katalog Publik** | `GET /api/games`, `GET /api/games/{slug}`, `GET /api/products` | Filter taxonomy & metadata katalog |
| **Order & Payment** | `POST /api/games/{game}/validate-account`, `GET/POST /api/orders`, `GET /api/orders/{order}`, `POST /api/orders/{order}/cancel`, `POST /api/payments` | Customer ownership, pembatalan manual terproteksi, & rate-limited |
| **Webhooks** | `POST /api/webhooks/payment`, `POST /api/webhooks/topup/iak` | Webhook Midtrans aktif; callback inbox IAK terisolasi & nonaktif default (`IAK_CALLBACK_ENABLED=false`) |
| **Admin API** (`/api/admin/*`) | `dashboard`, `games`, `products`, `orders`, `payments`, `top-ups`, `users`, `audit-logs`, **`provider-mappings`** | Middleware `['auth:sanctum', 'admin', 'throttle:admin']`. Catatan: `/api/admin/provider-mappings` tersedia di **Backend API saja** dan belum memiliki halaman UI di frontend. |

### 2. Artisan Commands Tersedia

Diverifikasi langsung dari `app/Console/Commands/`:

| Command & Signature | Fungsi |
| --- | --- |
| `php artisan app:create-admin` | Membuat akun admin pertama secara interaktif (hanya diizinkan saat `APP_ENV=local`). |
| `php artisan orders:expire-unpaid {--batch-size=}` | Memindai dan mengekspirasikan order belum dibayar yang melewati batas waktu serta masa tenggang Snap secara aman di bawah lock. |
| `php artisan payments:reconcile {--payment=} {--order=}` | Rekonsiliasi status satu payment lokal (`--payment=<id>` atau `--order=<midtrans_order_id>`) ke Midtrans Get Status API. |
| `php artisan topups:recover --order=<order_number>` | Pemulihan idempotent satu order `PAID` yang belum selesai fulfillment (menolak `reconciliation_required = true`, `REFUNDED`, atau state ambigu). |
| `php artisan iak:price-list {--status=active} {--export}` | Preview read-only katalog IAK Sandbox (`active`, `all`, `non-active`), serta opsional ekspor snapshot JSON ter-sanitasi ke `storage/app/iak-catalogs/`. |
| `php artisan iak:catalog-match {--dry-run} {--catalog=} {--json}` | Dry-run pencocokan snapshot katalog lokal IAK di `storage/app/iak-catalogs/` terhadap produk internal tanpa menulis database. |

---

## H. Queue & Operasional

- **Queue Connection:** Menggunakan `QUEUE_CONNECTION=database` (`config/queue.php`) dengan `retry_after = 90` detik.
- **Beban Kerja Queue (`ProcessTopUp` & `VerifyEmailQueuedNotification`):**
  - `App\Jobs\ProcessTopUp`: `ShouldQueue` + `ShouldBeUnique` (`uniqueFor = 300`), `$tries = 3`, `$timeout = 60` detik, `$backoff = [10, 30, 60]`.
  - `App\Notifications\VerifyEmailQueuedNotification`: `ShouldQueue` + `ShouldQueueAfterCommit`, `$tries = 3`, `$timeout = 30` detik, `$backoff = [10, 30, 60]`.
- **Operasional Demo:** Worker **wajib dijalankan manual** (`php artisan queue:work database --tries=3 --sleep=3 --timeout=60`) agar order `paid` dan pengiriman email verifikasi terantre diproses. Hindari `composer run dev` untuk demo karena menjalankan `queue:listen --tries=1`.
- **Recovery & Scheduler:** `routes/console.php` mendaftarkan `orders:expire-unpaid` setiap menit (`everyMinute()->withoutOverlapping(10)`). Sementara itu `payments:reconcile` dan `topups:recover` sengaja dibatasi satu target per eksekusi manual, dan batch recovery sweep (`*-stale`) tetap berstatus desain (*belum diimplementasikan*).

Lihat detail di [Queue Worker Operations](docs/QUEUE_WORKER_OPERATIONS.md), [Scheduler Operations](docs/SCHEDULER_OPERATIONS.md), dan [Safe Batch Sweep Design](docs/SAFE_BATCH_SWEEP_DESIGN.md).

---

## I. Testing & CI

Perintah pengujian yang terverifikasi pada repository:

```bash
# 1. Seluruh test suite backend (SQLite in-memory sesuai phpunit.xml)
php vendor/bin/pest

# 2. Pengujian terhadap PostgreSQL lokal (membutuhkan database test pada phpunit.pgsql.xml)
php vendor/bin/pest -c phpunit.pgsql.xml

# 3. Formatting check sesuai cakupan Backend CI (.github/workflows/ci.yml)
./vendor/bin/pint --test \
  app/Services/Admin \
  app/Http/Controllers/Api/Admin \
  app/Http/Requests/Admin \
  app/Http/Resources/Admin \
  app/Providers/AppServiceProvider.php \
  tests/Feature/ProfileRateLimitTest.php \
  tests/Feature/ScheduleSecurityTest.php \
  tests/Feature/Admin
```

**Cakupan GitHub Actions CI ([`.github/workflows/ci.yml`](.github/workflows/ci.yml)):**
- Menjalankan validasi `composer validate --strict`, scoped `pint --test`, dan `./vendor/bin/pest` dengan `APP_ENV=testing` pada **SQLite in-memory**.
- Workflow CI saat ini **tidak** menjalankan container PostgreSQL maupun full-repo Pint scan.

---

## J. Keterbatasan yang Diketahui

1. **Account validation masih format-only / stub:** `OrderService::validateGameAccount()` hanya validasi format dan dummy username, bukan verifikasi ke API publisher game asli.
2. **Mock provider hanya simulasi:** `MockTopUpProvider` tidak mengirim item atau saldo ke akun game mana pun.
3. **Steam Wallet tanpa pengiriman voucher nyata:** Belum ada secure voucher PIN/SN storage dan delivery.
4. **IAK SKU belum terverifikasi live:** Kredensial dan output katalog Sandbox aktual IAK belum tersedia di environment demo, sehingga 130 produk belum berstatus `VERIFIED_MATCH`.
5. **IAK adapter belum terhubung ke fulfillment orchestrator:** `TopUpProviderManager` hanya mengaktifkan `mock`.
6. **IAK callback inbox terisolasi & nonaktif:** `POST /api/webhooks/topup/iak` tidak memproses status transaksi dan default disabled.
7. **Queue worker dijalankan manual saat demo lokal:** Menggunakan `php artisan queue:work`.
8. **Batch recovery sweep (`*-stale`) & cron host lokal belum aktif:** `routes/console.php` sudah menjadwalkan `orders:expire-unpaid`, tetapi pada demo lokal cron OS belum dijalankan otomatis sehingga eksekusi dijalankan manual bila diperlukan; perintah batch `payments:reconcile-stale` / `topups:recover-stale` masih berupa spesifikasi desain.
9. **Template Supervisor/systemd belum diverifikasi di server produksi:** Hanya tersedia sebagai template konfigurasi.
10. **Restore drill PostgreSQL belum diverifikasi:** Runbook backup/recovery tersedia, tetapi uji pemulihan ke server terpisah belum dieksekusi.
11. **CSP masih Report-Only & verifikasi browser Midtrans Snap belum lengkap:** Kebijakan CSP frontend belum enforced dan pengujian visual browser end-to-end seluruh skenario belum selesai penuh.

---

## K. Indeks Dokumentasi

- [Portfolio & Engineering Handover](docs/PORTFOLIO_HANDOVER.md) — Ringkasan arsitektur, engineering, keamanan, pengujian, dan handover proyek.
- [Demo & Operational Runbook](docs/DEMO_RUNBOOK.md) — Panduan setup lokal, ngrok/webhook, dan pemantauan demo.
- [Queue Worker Operations](docs/QUEUE_WORKER_OPERATIONS.md) — Konfigurasi worker, monitoring antrean, dan recovery failed job.
- [Scheduler Operations](docs/SCHEDULER_OPERATIONS.md) — Operasional cron tunggal dan status `routes/console.php`.
- [Safe Batch Sweep Design](docs/SAFE_BATCH_SWEEP_DESIGN.md) — Spesifikasi desain command batch reconciliation/recovery (belum diimplementasikan).
- [PostgreSQL Backup & Recovery Runbook](docs/DATABASE_BACKUP_RECOVERY.md) — Prosedur `pg_dump`, retensi, dan restore terisolasi.
- [Entity Relationship Diagram (ERD)](docs/erd.md) — Entity Relationship Diagram dan struktur database aktual berdasarkan migration.
- [Requirements Document](docs/requirement.md) — Dokumen spesifikasi awal proyek.
- [User Flow](docs/userflow.md) — Diagram alur pengguna & transaksi awal proyek.
- [Template Supervisor Worker](docs/deployment/supervisor/topup-game-worker.conf.example)
- [Template systemd Worker](docs/deployment/systemd/topup-game-worker.service.example)
