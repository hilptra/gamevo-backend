# TopUp Game — Demo & Operational Runbook (Midtrans Sandbox + MockTopUpProvider)

Dokumen ini memandu operator dan reviewer menjalankan demo end-to-end **TopUp Game** secara lokal menggunakan **Midtrans Sandbox** dan **MockTopUpProvider**, serta menangani pemantauan queue, rekonsiliasi pembayaran, dan pemulihan fulfillment.

> **Peringatan Penting (`MockTopUpProvider`):**
> `TOPUP_PROVIDER=mock` menggunakan `MockTopUpProvider` yang hanya mensimulasikan proses fulfillment (termasuk delay simulasi `sleep(1)`) dan **tidak mengirim item/saldo ke akun game asli**. Untuk keamanan, `TopUpProviderManager` secara otomatis memblokir driver `mock` dengan `InvalidTopUpProviderException` apabila `APP_ENV=production`.

---

## 1. Prasyarat

Pastikan perangkat lokal sudah terpasang:
- **PHP 8.2+** (dengan ekstensi `pdo_pgsql`, `pgsql`, `curl`, `openssl`, `mbstring`)
- **Composer**
- **Node.js (LTS)** & **pnpm**
- **PostgreSQL** (disarankan PostgreSQL 14+, database target default: `topup_game`)
- **Tunnel lokal (opsional, mis. `ngrok`)** bila ingin menerima callback webhook langsung dari server Midtrans Sandbox ke mesin lokal.

---

## 2. Setup Environment

### 2.1 Backend (`topup-game-backend/.env`)

1. Salin template environment:
   ```bash
   cd topup-game-backend
   cp .env.example .env
   php artisan key:generate
   ```
2. Atur konfigurasi dasar berikut pada `topup-game-backend/.env` (gunakan kredensial Sandbox milik Anda sendiri, jangan pernah menyimpan secret asli ke Git):
   ```dotenv
   APP_ENV=local
   APP_DEBUG=true
   APP_URL=http://127.0.0.1:8000
   FRONTEND_URL=http://localhost:3000
   CORS_ALLOWED_ORIGINS=http://localhost:3000

   # Kosong jika akses langsung (artisan serve / Laragon).
   # Isi 127.0.0.1,::1 saat menggunakan ngrok lokal (lihat Bagian 4).
   TRUSTED_PROXIES=

   DB_CONNECTION=pgsql
   DB_HOST=127.0.0.1
   DB_PORT=5432
   DB_DATABASE=topup_game
   DB_USERNAME=postgres
   DB_PASSWORD=<password_postgres_lokal_anda>

   QUEUE_CONNECTION=database
   SESSION_DRIVER=database
   CACHE_STORE=database

   MIDTRANS_SERVER_KEY=<sandbox_server_key_anda>
   MIDTRANS_CLIENT_KEY=<sandbox_client_key_anda>
   # Opsional: kosongkan untuk integrasi legacy (fallback ke MIDTRANS_SERVER_KEY),
   # atau isi dengan Signature Secret Key Sandbox jika akun Midtrans memisahkan key webhook.
   MIDTRANS_SIGNATURE_KEY=
   MIDTRANS_IS_PRODUCTION=false

   TOPUP_PROVIDER=mock
   TOPUP_MOCK_MODE=always_success
   ```
3. Pastikan database PostgreSQL `topup_game` sudah siap (migrasi & seeder hanya dijalankan saat setup awal environment baru):
   ```bash
   php artisan migrate
   php artisan db:seed
   ```

### 2.2 Frontend (`topup-game-frontend/.env.local`)

1. Salin template environment:
   ```bash
   cd topup-game-frontend
   cp .env.example .env.local
   ```
2. Isi `topup-game-frontend/.env.local`:
   ```dotenv
   NEXT_PUBLIC_API_URL=http://localhost:8000/api
   NEXT_PUBLIC_MIDTRANS_CLIENT_KEY=<sandbox_client_key_anda>
   ```
   > **Jangan pernah** mengisi Midtrans Server Key (`MIDTRANS_SERVER_KEY`) pada `NEXT_PUBLIC_MIDTRANS_CLIENT_KEY`. Frontend memblokir nilai yang mengandung `Mid-server-`.

---

## 3. Menjalankan Layanan Aplikasi (3 Terminal)

Untuk alur order -> pembayaran -> webhook -> top-up otomatis berjalan utuh, jalankan ketiga proses ini secara bersamaan:

1. **Terminal 1 — Backend REST API (`http://127.0.0.1:8000`)**
   ```bash
   cd topup-game-backend
   php artisan serve --host=127.0.0.1 --port=8000
   ```

2. **Terminal 2 — Queue Worker (`database` queue)**
   ```bash
   cd topup-game-backend
   php artisan queue:work database --tries=3 --sleep=3 --timeout=60
   ```
   > **Catatan:** Jangan mengandalkan `composer run dev` untuk demo ini karena script tersebut menjalankan `php artisan queue:listen --tries=1` (mengubah retry default `$tries = 3`) serta `npm run dev` untuk Vite. Selalu gunakan perintah `php artisan queue:work` di atas agar sejalan dengan `ProcessTopUp` (`$tries = 3`, `$backoff = [10, 30, 60]`, dan `retry_after = 90` pada `config/queue.php`).

3. **Terminal 3 — Frontend Next.js (`http://localhost:3000`)**
   ```bash
   cd topup-game-frontend
   pnpm dev
   ```

---

## 4. Konfigurasi Midtrans Sandbox, Tunnel Webhook, & `TRUSTED_PROXIES`

Agar Midtrans Sandbox dapat mengirim notifikasi status pembayaran ke backend lokal:

1. Jalankan tunnel ke port backend (`8000`), misalnya dengan ngrok:
   ```bash
   ngrok http 8000
   ```
2. Perbarui `TRUSTED_PROXIES` pada `topup-game-backend/.env` agar IP proxy lokal tepercaya saat menerima header `X-Forwarded-*` dari ngrok (jangan gunakan wildcard `*`):
   ```dotenv
   TRUSTED_PROXIES=127.0.0.1,::1
   ```
   Jika sebelumnya menjalankan `php artisan config:cache`, bersihkan dengan `php artisan config:clear` setelah mengubah `.env`.
3. Buka **Midtrans Dashboard (Sandbox)** -> **Settings** -> **Configuration** -> atur **Payment Notification URL** menjadi:
   ```text
   https://<subdomain-ngrok-anda>/api/webhooks/payment
   ```

---

## 5. Alur Demo Transaksi End-to-End

1. Buka `http://localhost:3000` di browser dan masuk melalui `/login` (atau daftar akun baru di `/register`).
2. Pilih salah satu game dari katalog, lalu pilih nominal/produk top-up.
3. Pada halaman checkout (`/checkout`), masukkan ID Akun Game (dan Server ID jika game mewajibkannya) -> klik validasi akun -> konfirmasi pembuatan order.
4. Pada halaman pembayaran (`/payment/[orderId]`), klik **Bayar Sekarang**. Backend memanggil `POST /api/payments` dan mengembalikan `snap_token` Sandbox.
5. Selesaikan simulasi pembayaran pada popup Midtrans Sandbox (atau gunakan **Midtrans Sandbox Payment Simulator** dengan kode pembayaran / VA yang muncul).
6. Midtrans mengirim webhook ke `POST /api/webhooks/payment`. Setelah signature SHA-512, `currency`, nominal, dan status terverifikasi, `PaymentWebhookService` mengubah order menjadi `paid` lalu men-dispatch `ProcessTopUp::dispatch($order)->afterCommit()`.
7. Queue worker di Terminal 2 mengeksekusi `ProcessTopUp`, memanggil `MockTopUpProvider`, dan memperbarui status akhir menjadi `success`.
8. Polling otomatis pada `/payment/[orderId]` atau `/orders/[id]` (interval 3 detik, maksimal 2 menit) menampilkan progres `Menunggu Pembayaran` -> `Pembayaran Diterima` -> `Top-Up Diproses` -> `Top-Up Selesai`.

---

## 6. Pemantauan Queue, Failed Jobs, & Logs

Gunakan pemeriksaan read-only berikut bila transaksi tampak melambat atau tertahan:

1. **Periksa Terminal 2 (`queue:work`):** Pastikan worker aktif tanpa error koneksi database.
2. **Periksa daftar job yang gagal melalui Artisan:**
   ```bash
   cd topup-game-backend
   php artisan queue:failed
   ```
3. **Periksa antrean tertahan di PostgreSQL (`psql` atau klien DB, hanya `SELECT`):**
   ```sql
   SELECT id, queue, attempts, available_at, created_at FROM jobs ORDER BY id DESC LIMIT 20;
   SELECT id, uuid, queue, failed_at FROM failed_jobs ORDER BY failed_at DESC LIMIT 20;
   SELECT id, order_number, status, updated_at FROM orders WHERE status IN ('paid', 'processing') ORDER BY id DESC LIMIT 20;
   ```
4. **Periksa log aplikasi:**
   Buka `topup-game-backend/storage/logs/laravel.log` (atau jalankan `php artisan pail` saat sesi demo) dan cari entri terkait:
   - `Midtrans Snap token creation failed`
   - `Midtrans webhook invalid signature`
   - `Top-up provider call failed with uncertain outcome; reconciliation required`
   - `manual review required` / `manual handling required`

---

## 7. Perbedaan `payments:reconcile` vs `topups:recover`

Kedua command Artisan ini menangani **lapisan yang berbeda** dan **bukan command yang saling menggantikan**. Keduanya juga memaksa eksekusi satu target saja (rekonsiliasi/pemulihan massal ditolak secara default).

| Command | Lapisan & Fungsi | Target Identifier | Kapan Digunakan |
| :--- | :--- | :--- | :--- |
| `php artisan payments:reconcile --payment=<payment_id>` | **Payment Reconciliation:** Memanggil Midtrans Get Status API lalu menyinkronkan status `Payment` dan `Order` via `PaymentWebhookService::applyStatusPayload()`. | ID baris lokal di tabel `payments` (`--payment`) | Webhook Midtrans tertunda/hilang, status `snap_uncertain`, atau payment lokal masih `pending` padahal pembayaran Sandbox sudah dilakukan. |
| `php artisan payments:reconcile --order=<midtrans_order_id>` | **Payment Reconciliation:** Sama seperti di atas, menargetkan transaksi berdasarkan referensi Midtrans. | `payments.midtrans_order_id` (`--order`, mis. `ORD-...` atau `ORD-...-2`) | Saat Anda memiliki `midtrans_order_id` dari dashboard/simulator Midtrans dan ingin menyinkronkan status payment lokal. |
| `php artisan topups:recover --order=<order_number>` | **Fulfillment Recovery:** Mengulang pemanggilan `TopUpProviderInterface` secara aman & idempotent menggunakan `idempotency_key` yang sama. | `orders.order_number` (`--order`) | **Hanya** bila pembayaran sudah `PAID` (`payments.status = paid`), tetapi fulfillment gagal definitif (mis. `top_up_transactions.status = failed` dengan respons provider definitif) dan `reconciliation_required = false`. |

> **Aturan Keamanan `topups:recover`:**
> Command `topups:recover` akan **menolak eksekusi** jika payment belum `PAID`, berstatus `REFUNDED`, `order` / `top_up_transactions` sudah `success`, `reconciliation_required = true`, atau status top-up ambigu (`in_flight`, `reconciling`, atau `pending` yang sudah memiliki `submitted_at`).

---

## 8. Penanganan Kasus Khusus: Failed Top-Up, Late Settlement, & Refund

- **Top-Up Gagal (`PAID` + `top_up_transactions.status = failed`):**
  1. Periksa penyebab pada `top_up_transactions.response_payload` dan `storage/logs/laravel.log`.
  2. Jika `reconciliation_required = false` dan kegagalan bersifat definitif, jalankan:
     ```bash
     php artisan topups:recover --order=<order_number>
     ```
  3. Jika `reconciliation_required = true` atau status `reconciling`, **jangan** memaksa retry otomatis sebelum memverifikasi status di sisi provider (untuk mencegah top-up ganda).
- **Late Settlement (`late_settlement_requires_review`):**
  - Terjadi ketika notifikasi `settlement` diterima saat order lokal sudah `expired` atau `failed`.
  - Sistem menjaga `order.status` tetap non-paid dan **tidak** men-dispatch `ProcessTopUp` secara otomatis.
  - UI menampilkan informasi bahwa pembayaran sudah diterima dan membutuhkan rekonsiliasi manual (tanpa meminta user membayar ulang). Operator melakukan verifikasi dan keputusan manual sebelum memproses atau merefund dana.
- **Refund (`refund_requires_review`):**
  - Jika refund terjadi sebelum fulfillment dimulai, order ditandai `failed` dan attempt pembayaran baru diblokir (`PaymentService` menolak order yang memiliki riwayat `REFUNDED`).
  - Jika refund masuk saat atau setelah fulfillment dimulai/selesai (`ProcessTopUp` atau `TopUpRecoveryService` mendeteksi `PaymentStatus::REFUNDED`), sistem mempertahankan `reconciliation_required = true` dan mencatat `Log::warning(... manual review required)` di `storage/logs/laravel.log` untuk ditindaklanjuti secara manual oleh tim operasional.
