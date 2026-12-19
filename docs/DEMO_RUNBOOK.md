# GAMEVO STORE (TopUp Game) — Demo & Operational Runbook (Midtrans Sandbox + MockTopUpProvider)

> **Status Portfolio:** `READY FOR PORTFOLIO DEMONSTRATION WITH LIMITATIONS`
>
> Dokumen ini memandu developer, operator, dan portfolio reviewer menjalankan demonstrasi end-to-end **GAMEVO STORE (TopUp Game)** secara lokal menggunakan **Midtrans Sandbox** dan **`MockTopUpProvider`**, termasuk setup akun admin, Mailpit untuk verifikasi email lokal, pemantauan queue, kedaluwarsa & pembatalan order, rekonsiliasi pembayaran, pemulihan fulfillment, dan batasan integrasi.

> **Peringatan Penting (`MockTopUpProvider` & Sandbox Only):**
> - Pembayaran hanya berjalan pada **Midtrans Sandbox** (`MIDTRANS_IS_PRODUCTION=false`). Tidak ada transaksi uang sungguhan.
> - `TOPUP_PROVIDER=mock` menggunakan `MockTopUpProvider` yang hanya mensimulasikan proses fulfillment (termasuk delay simulasi `sleep(1)`) dan **tidak mengirim item, diamond, saldo, maupun voucher/PIN ke akun game asli**.
> - Untuk keamanan, `TopUpProviderManager` secara otomatis memblokir driver `mock` dengan `InvalidTopUpProviderException` apabila `APP_ENV=production`.

---

## 1. Prasyarat Lingkungan Lokal

Pastikan komponen berikut tersedia di lingkungan lokal Anda (misalnya Laragon di Windows atau setup lokal setara):

1. **PHP 8.2+** dan **Composer**
2. **PostgreSQL** dengan database lokal (misalnya `topup_game`)
3. **Node.js** dan **pnpm** untuk `topup-game-frontend`
4. **Akun Midtrans Sandbox** (Server Key, Client Key, dan opsional Signature Key dari Midtrans Sandbox Dashboard — jangan pernah menggunakan key Production)
5. **ngrok** (atau tunnel HTTPS sejenis) jika ingin menguji callback/webhook Midtrans Sandbox dari internet ke backend lokal
6. **Mailpit** *(opsional, disarankan)* jika ingin meninjau email verifikasi akun (`VerifyEmailQueuedNotification`) lewat SMTP lokal (`127.0.0.1:1025`, Web UI `http://localhost:8025`) alih-alih `MAIL_MAILER=log`

---

## 2. Konfigurasi Mode Demo (`Demo Mode Configuration`)

Salin `.env.example` menjadi `.env` pada backend (`topup-game-backend`), lalu pastikan nilai mode demo berikut aktif pada `.env`:

```powershell
Copy-Item .env.example .env
php artisan key:generate
```

Ringkasan konfigurasi inti untuk mode demo lokal:

| Variabel | Nilai Demo | Fungsi |
|---|---|---|
| `APP_ENV` | `local` | Mengaktifkan guard lokal termasuk perintah `php artisan app:create-admin` dan mengizinkan driver `mock` |
| `APP_URL` | `http://127.0.0.1:8000` | Wajib cocok persis dengan host/port backend aktual agar signed URL verifikasi email valid |
| `FRONTEND_URL` | `http://localhost:3000` | Tujuan redirect tautan verifikasi email (`/verify-email`) & reset password |
| `QUEUE_CONNECTION` | `database` | Menyimpan job fulfillment `ProcessTopUp` dan notifikasi `VerifyEmailQueuedNotification` di database |
| `MAIL_MAILER` | `log` *(atau `smtp` + Mailpit `127.0.0.1:1025`)* | Mengirim email verifikasi terantre ke log atau inbox lokal Mailpit |
| `MIDTRANS_SERVER_KEY` | `<sandbox_server_key>` | Server key Midtrans Sandbox |
| `MIDTRANS_CLIENT_KEY` | `<sandbox_client_key>` | Client key Midtrans Sandbox (digunakan frontend Snap) |
| `MIDTRANS_SIGNATURE_KEY` | *(kosong atau key khusus)* | Opsional: kosong = fallback ke `MIDTRANS_SERVER_KEY`; isi jika akun Sandbox memisahkan key signature webhook |
| `MIDTRANS_IS_PRODUCTION` | `false` | Wajib `false` untuk menjaga transaksi tetap di Midtrans Sandbox |
| `ORDER_PAYMENT_EXPIRY_MINUTES` | `15` | Batas waktu order belum dibayar (`min. 5` menit, mengikuti `ORDER_SNAP_MIN_DURATION_MINUTES`) |
| `ORDER_EXPIRE_BATCH_SIZE` | `100` | Maksimum order overdue yang diproses per batch `orders:expire-unpaid` |
| `ORDER_SNAP_REUSE_BUFFER_SECONDS` | `60` | Buffer aman sebelum deadline untuk menolak reuse Snap token lama |
| `ORDER_EXPIRE_SNAP_GRACE_SECONDS` | `120` | Masa tenggang setelah `snap_session_expires_at` sebelum order ditutup otomatis |
| `TOPUP_PROVIDER` | `mock` | Mengaktifkan `MockTopUpProvider` |
| `TOPUP_MOCK_MODE` | `always_success` | Mode simulasi fulfillment default (`always_success`) |
| `IAK_ENABLED` | `false` | Menonaktifkan integrasi IAK (IAK belum dihubungkan ke flow fulfillment demo) |
| `IAK_IS_PRODUCTION` | `false` | Guard eksplisit non-production IAK |
| `IAK_BASE_URL` | `https://prepaid.iak.dev` | Host Sandbox resmi IAK untuk persiapan masa depan |
| `IAK_CALLBACK_ENABLED` | `false` | Menonaktifkan endpoint callback IAK secara default |

> **Catatan Keamanan `.env`:** Jangan pernah commit `.env`, menuliskan kredensial asli di dokumentasi, atau mencampur key Midtrans Production ke environment demo.

Inisialisasi schema dan data katalog awal (hanya pada setup database baru):

```powershell
php artisan migrate
php artisan db:seed
```

Pada `topup-game-frontend`, pastikan `.env.local` mengarah ke URL backend lokal serta menggunakan Midtrans Client Key Sandbox yang sama dengan backend (`NEXT_PUBLIC_API_URL`, `NEXT_PUBLIC_MIDTRANS_CLIENT_KEY`).

---

## 3. Setup Akun Admin (`Admin Account Setup`)

Akun admin **tidak dibuat otomatis oleh seeder** demi menjaga kebersihan kredensial. Gunakan perintah Artisan khusus berikut pada environment `local`:

```powershell
php artisan app:create-admin
```

Detail perilaku `CreateAdminCommand` (`app:create-admin`):

- **Environment Guard:** Hanya dapat dijalankan ketika `APP_ENV=local`. Di environment selain `local`, perintah akan menolak eksekusi.
- **Mode Interaktif (Tanpa Flag CLI):** Perintah tidak menerima opsi/flag CLI untuk password atau email. Anda akan diminta mengisi secara interaktif:
  1. `Nama admin`
  2. `Email admin`
  3. `Password admin` *(input tersembunyi/masked, minimal 8 karakter)*
  4. `Konfirmasi password admin` *(input tersembunyi/masked, harus cocok)*
- **Idempotensi & Guard Role:**
  - Jika email sudah terdaftar dengan role `admin`, perintah tetap aman/idempoten tanpa merusak akun.
  - Jika email sudah terdaftar sebagai `customer`, perintah **menolak** eksekusi dan tidak mempromosikan akun customer menjadi admin.
  - Akun admin yang dibuat langsung memiliki `email_verified_at` terisi.
- **Kebersihan Kredensial:** Gunakan password lokal yang unik, jangan simpan kredensial admin di repository, screenshot publik, atau dokumentasi.

---

## 4. Menjalankan Server Demo (3 Terminal Terpisah)

Jalankan ketiga proses berikut pada terminal terpisah agar API, queue fulfillment, dan UI berjalan bersamaan:

**Terminal 1 — Backend API (`topup-game-backend`):**
```powershell
php artisan serve
```

**Terminal 2 — Queue Worker (`topup-game-backend`):**
```powershell
php artisan queue:work database --tries=3 --sleep=3 --timeout=60
```
> Job fulfillment `ProcessTopUp` dan notifikasi `VerifyEmailQueuedNotification` berjalan secara asynchronous melalui database queue (`QUEUE_CONNECTION=database`). Opsi `--tries=3 --sleep=3 --timeout=60` selaras dengan `ProcessTopUp::$tries = 3`, `$timeout = 60`, dan `DB_QUEUE_RETRY_AFTER=90` pada `config/queue.php`. Jika Terminal 2 tidak aktif, pembayaran yang sudah lunas (`PAID`) dan pengiriman email verifikasi terantre akan tertahan menunggu worker. Untuk menguji auto-expiration order overdue secara lokal tanpa menjalankan cron OS, jalankan `php artisan orders:expire-unpaid` sesuai kebutuhan.

**Terminal 3 — Frontend (`topup-game-frontend`):**
```powershell
pnpm dev
```

---

## 5. Konfigurasi Webhook Midtrans Sandbox (`ngrok` & `TRUSTED_PROXIES`)

Agar Midtrans Sandbox dapat mengirim notification webhook ke backend lokal:

1. Jalankan tunnel HTTPS ke port backend lokal (`8000`):
   ```powershell
   ngrok http 8000
   ```
2. Salin URL HTTPS ngrok (misalnya `https://<id>.ngrok-free.app`) dan pasang Notification URL pada **Midtrans Sandbox Dashboard**:
   `https://<id>.ngrok-free.app/api/webhooks/payment`
3. Jika diperlukan agar request proxy/ngrok terbaca dengan benar di backend lokal, sesuaikan `TRUSTED_PROXIES` pada `.env` lokal sesuai kebutuhan environment Anda (jangan gunakan konfigurasi permisif di lingkungan non-lokal tanpa kontrol proxy).
4. Jika Anda menjalankan demo tanpa ngrok (atau webhook tertunda), status pembayaran tetap dapat disinkronkan secara manual per target menggunakan perintah rekonsiliasi (`php artisan payments:reconcile --payment=<id>` atau `php artisan payments:reconcile --order=<midtrans_order_id>`).

---

## 6. Alur Demonstrasi End-to-End (11 Langkah) & Transparansi Simulasi

Ikuti alur berikut saat melakukan demo ke reviewer:

1. **Registrasi, Verifikasi Email, & Pilih Game/Produk:** Buka frontend (`http://localhost:3000`), daftar akun lalu konfirmasi verifikasi email lewat tautan Mailpit/log di halaman `/verify-email`, atau langsung jelajahi katalog **GAMEVO STORE** dan pilih produk.
2. **Validasi Akun Game (Limitation Notice):** Masukkan User ID (dan Server ID jika game memerlukannya).
   - **Batasan Penting:** Endpoint `POST /api/games/{game}/validate-account` (`OrderService::validateGameAccount()`) saat ini bersifat **format-only / MVP stub** (menghasilkan placeholder seperti `Player_` + 4 karakter terakhir), **bukan** verifikasi live ke server publisher game.
3. **Pembuatan Order (`POST /api/orders`) & Batas Waktu:** Submit checkout di halaman `/checkout`; backend memvalidasi produk/game aktif, mengunci `product_name_snapshot` & `price_snapshot`, dan menghitung `expires_at` (`pending`). Pada halaman `/orders/[id]` dan `/payment/[orderId]`, countdown waktu bayar tampil dan tombol **Batalkan Pesanan** (`POST /api/orders/{order}/cancel`) tersedia selama tidak diblokir sesi pembayaran aktif.
4. **Inisiasi Pembayaran (`POST /api/payments`):** Pada halaman `/payment/[orderId]`, frontend memanggil `POST /api/payments` untuk membuat atau menggunakan ulang record `Payment` aktif serta memperoleh `snap_token` Midtrans Sandbox.
5. **Pembayaran via Midtrans Snap Sandbox:** Customer membuka popup Midtrans Snap Sandbox menggunakan `snap_token` tersebut dan menyelesaikan simulasi pembayaran (misalnya Virtual Account / QRIS / e-wallet simulator di Midtrans Sandbox).
6. **Webhook `/api/webhooks/payment` & Status Pembayaran `PAID`:** Midtrans mengirim notification ke `POST /api/webhooks/payment` (atau disinkronkan manual dengan `php artisan payments:reconcile --payment=<id>` / `--order=<midtrans_order_id>`). Status `Payment` berubah menjadi `PAID`.
   - **Prinsip Penting:** Status `PAID` menandakan **pembayaran telah lunas**, **bukan** berarti top-up langsung `SUCCESS`.
7. **Eksekusi Asynchronous `ProcessTopUp`:** Webhook/rekonsiliasi mendispatch job `ProcessTopUp` ke queue (`Terminal 2`), yang memanggil `MockTopUpProvider` (dengan delay simulasi `sleep(1)`).
8. **Verifikasi Transparansi Simulasi di Customer UI:** Buka halaman detail/riwayat order customer (`/orders` atau `/orders/[id]`).
   - Backend API (`OrderResource`, serta `AdminOrderResource` dan `AdminTopUpResource`) menyertakan metadata `is_simulated` (`boolean`) dan `environment` (`"demo" | null`).
   - Frontend (`isSimulatedTopUp()`) hanya menampilkan badge **`Simulasi Demo`** ketika `is_simulated === true` (transaksi historis atau non-mock tidak dilabeli secara keliru).
9. **Verifikasi Batasan Item & Voucher:** Jelaskan secara jujur kepada reviewer bahwa:
   - Produk direct top-up tidak mengirimkan item ke akun game asli karena menggunakan `MockTopUpProvider`.
   - Produk voucher seperti **Steam Wallet** pada mode `MockTopUpProvider` **tidak menghasilkan atau mengirimkan kode PIN / Serial Number (SN) asli**.
10. **Verifikasi Panel Admin:** Login ke `/admin` menggunakan akun yang dibuat lewat `php artisan app:create-admin`. Periksa:
    - Dashboard analytics, Orders, Payments, Top-Up Transactions (terlihat metadata simulasi), Users, dan Audit Logs.
11. **Tutup Sesi Demo / Inspeksi Logs:** Periksa log aplikasi atau output worker bila ingin menunjukkan jejak audit dan ketahanan concurrency lock (`Order -> Payment -> TopUpTransaction`).

---

## 7. Pemantauan Queue, Failed Jobs, Rekonsiliasi, & Recovery

### A. Pemantauan Queue dan Logs

- Periksa terminal `php artisan queue:work database --tries=3 --sleep=3 --timeout=60` untuk melihat job `ProcessTopUp` yang berjalan.
- Periksa job gagal melalui:
  ```powershell
  php artisan queue:failed
  ```
- Periksa log Laravel di `storage/logs/laravel.log` untuk detail exception atau webhook rejection.

### B. Perbedaan `payments:reconcile` vs `topups:recover`

Kedua perintah operasional ini dirancang hanya untuk **satu target spesifik per eksekusi** — keduanya **wajib** menerima parameter target yang valid dan tidak dapat dijalankan tanpa parameter (eksekusi massal dilarang secara default dan akan gagal dengan `exit code 1`):

1. **`php artisan payments:reconcile --payment=<id>`** atau **`php artisan payments:reconcile --order=<midtrans_order_id>`**
   - **Opsi wajib (pilih salah satu atau keduanya):**
     - `--payment=<id>`: ID payment lokal berupa bilangan bulat positif (`[1-9]\d*`).
     - `--order=<midtrans_order_id>`: `midtrans_order_id` yang dikirim ke Midtrans (tidak boleh kosong).
   - **Fokus:** Menyelaraskan status satu **Payment** dengan status aktual di **Midtrans Sandbox** (misalnya webhook gagal terkirim, ngrok mati saat bayar, atau status pembayaran masih `pending` di database padahal di Midtrans sudah `settlement`).
   - Bila Midtrans menyatakan pembayaran valid dan lunas, rekonsiliasi memperbarui status pembayaran secara monotonik dan mendispatch `ProcessTopUp` jika fulfillment belum berjalan.

2. **`php artisan topups:recover --order=<order_number>`**
   - **Opsi wajib:** `--order=<order_number>` (`order_number` internal yang tidak boleh kosong).
   - **Fokus:** Menangani satu **TopUpTransaction** yang sudah dibayar (`PAID`) tetapi fulfillment-nya tertahan atau gagal sementara sesuai aturan eligibilitas `TopUpRecoveryService` (menolak transaksi yang berstatus `REFUNDED`, `reconciliation_required = true`, atau state ambigu).

3. **`php artisan orders:expire-unpaid [--batch-size=<N>]`**
   - **Opsi opsional:** `--batch-size=<N>` (bilangan bulat positif, default mengikuti `ORDER_EXPIRE_BATCH_SIZE=100`).
   - **Fokus:** Memindai order `pending` yang telah melewati `expires_at` maupun masa tenggang `snap_session_expires_at` secara terbatch di bawah lock (`Order → Payment → TopUpTransaction`) agar order tidak ditutup selagi sesi Snap eksternal berpotensi masih berjalan.

### C. Penanganan Failed Top-Up, Late Settlement, & Refund

- **Late Settlement:** Webhook atau `payments:reconcile` yang menerima `settlement` setelah order ditutup lokal (`expired` / `cancelled`) tetap mencatat status pembayaran secara monotonik bersama penanda persisten **`late_settlement_requires_review`**, memblokir retry payment baru, **tidak pernah** mendispatch fulfillment otomatis, dan menampilkan peringatan di Customer maupun Admin UI.
- **Status `reconciling`:** Transaksi top-up dengan status `reconciling` menunjukkan hasil provider belum pasti atau sedang dalam proses inquiry/verifikasi. **Dilarang melakukan blind retry (`process()`)** pada transaksi `reconciling` karena berisiko menimbulkan fulfillment ganda jika integrasi vendor aktif.
- **Failed Top-Up & Refund:** Jika top-up benar-benar gagal permanen setelah pembayaran lunas, penanganan refund mengikuti guard database dan kebijakan operasional admin; jangan ubah data historis database secara manual.

---

## 8. Troubleshooting Umum

| Gejala | Penyebab Umum | Langkah Penanganan |
|---|---|---|
| Status pembayaran `PAID`, tetapi top-up tetap pending/tidak selesai | Queue worker belum berjalan atau worker mati | Jalankan `php artisan queue:work database --tries=3 --sleep=3 --timeout=60` di Terminal 2; cek `php artisan queue:failed` dan jalankan `php artisan topups:recover --order=<order_number>` bila perlu |
| Pembayaran sudah diselesaikan di Snap Sandbox, tetapi status di aplikasi belum berubah | Webhook Midtrans tidak masuk (ngrok tidak aktif / URL webhook salah / signature key tidak cocok) | Pastikan ngrok aktif & mengarah ke port `8000`, cek URL `POST /api/webhooks/payment` di Midtrans Sandbox, cek `MIDTRANS_SIGNATURE_KEY`, lalu jalankan `php artisan payments:reconcile --payment=<id>` atau `--order=<midtrans_order_id>` |
| Error autentikasi / gagal membuat Snap Token | Kredensial Midtrans Sandbox salah atau menggunakan key Production padahal `MIDTRANS_IS_PRODUCTION=false` | Verifikasi `MIDTRANS_SERVER_KEY` dan `MIDTRANS_CLIENT_KEY` dari tab **Sandbox** di Midtrans Dashboard, pastikan `MIDTRANS_IS_PRODUCTION=false` |
| Perintah `php artisan app:create-admin` ditolak | `APP_ENV` bukan `local` atau email sudah terdaftar sebagai `customer` | Pastikan `APP_ENV=local` di `.env` dan gunakan email khusus admin yang belum terdaftar sebagai customer |
| Muncul status `reconciling` pada transaksi top-up | Outcome fulfillment belum pasti dan memerlukan inquiry / review | **Jangan retry secara membabi buta.** Periksa log; `php artisan topups:recover --order=<order_number>` sengaja menolak transaksi dengan `reconciliation_required = true` agar tidak terjadi submission ganda |
| Mengira IAK akan memproses top-up saat demo | Integrasi IAK memang belum diaktifkan pada alur fulfillment demo | Pastikan `TOPUP_PROVIDER=mock`, `IAK_ENABLED=false`, dan `IAK_CALLBACK_ENABLED=false`. Fitur IAK yang ada saat ini hanya fondasi terisolasi (adapter, callback inbox, price-list discovery/matcher) |

---

## 9. Batasan Operasional & Referensi Lanjutan (`Operations Boundary`)

Aplikasi pada konfigurasi demo lokal ini **tidak** menjalankan daemon scheduler host atau supervisor secara otomatis. Pada file `routes/console.php`, saat ini terdaftar satu scheduled task **`orders:expire-unpaid`** (`everyMinute()->withoutOverlapping(10)`), sedangkan rekonsiliasi pembayaran maupun recovery tetap dijalankan manual per target melalui CLI dan spesifikasi batch sweep (`*-stale`) baru berstatus desain. Rincian operasional lanjutan tersedia pada dokumen terkait berikut:

- [Queue Worker Operations](QUEUE_WORKER_OPERATIONS.md) — Konfigurasi dan operasional worker queue (Supervisor / systemd) untuk deployment.
- [Scheduler Operations](SCHEDULER_OPERATIONS.md) — Operasional cron Laravel Scheduler.
- [Safe Batch Sweep Design](SAFE_BATCH_SWEEP_DESIGN.md) — Spesifikasi teknis batch sweep rekonsiliasi dan recovery yang aman.
- [Database Backup & Recovery](DATABASE_BACKUP_RECOVERY.md) — Prosedur backup logis PostgreSQL (`pg_dump`), verifikasi integritas, dan restore.
