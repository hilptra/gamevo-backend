# User Flow

> **DOCUMENT STATUS: HISTORICAL USER FLOW — UPDATED WITH IMPLEMENTATION NOTES**
>
> - Diagram alur di bawah dipertahankan sebagai catatan historis desain MVP.
> - Pada beberapa bagian ditambahkan **Catatan Implementasi Aktual** agar selaras dengan kode terkini (`routes/api.php`, services, dan frontend Next.js), serta untuk meluruskan detail MVP yang telah berubah.
> - Target status portfolio: **`READY FOR PORTFOLIO DEMONSTRATION WITH LIMITATIONS`**. Lihat [README Backend](../README.md), [ERD Aktual](erd.md), dan [Demo Runbook](DEMO_RUNBOOK.md).

---

Dokumen ini menjelaskan alur penggunaan sistem dari sisi customer dan
admin, untuk dijadikan acuan saat membangun UI (web & mobile) maupun
endpoint API di backend.

---

## 1. Flow Customer — Registrasi & Login

```mermaid
flowchart TD
    A[Buka aplikasi/web] --> B{Sudah punya akun?}
    B -- Tidak --> C[Isi form register: nama, email, password]
    C --> D[Submit ke POST /api/auth/register]
    D --> E[Akun dibuat, auto login]
    B -- Ya --> F[Isi form login: email, password]
    F --> G[Submit ke POST /api/auth/login]
    G --> H{Valid?}
    H -- Ya --> I[Terima token Sanctum, simpan di client]
    H -- Tidak --> J[Tampilkan pesan error]
    E --> K[Masuk ke Home]
    I --> K
```

**Catatan Implementasi Aktual:**
- **Web (Next.js):** Menggunakan **Laravel Sanctum Personal Access Token (Bearer token)** yang disimpan di `localStorage` dengan key `'token'` (`src/lib/token-storage.ts`), disisipkan pada setiap request via Axios interceptor (`Authorization: Bearer <token>`), dan disinkronkan lintas tab oleh `AuthProvider`. Implementasi aktual **tidak** menggunakan cookie `httpOnly` maupun refresh token terpisah.
- **Mobile (Flutter):** Tidak diimplementasikan pada proyek portofolio web-only saat ini.

---

## 2. Flow Customer — Browsing & Membuat Order

```mermaid
flowchart TD
    A[Home] --> B[Lihat daftar game GET /api/games]
    B --> C[Pilih game]
    C --> D[Lihat daftar produk/nominal GET /api/games/id/... atau GET /api/products?game_id=]
    D --> E[Pilih produk]
    E --> F[Isi User ID]
    F --> G{Game butuh Server ID?}
    G -- Ya --> H[Isi Server ID]
    G -- Tidak --> I[Lewati]
    H --> J[Validasi akun POST /api/games/id/validate-account]
    I --> J
    J --> K{Akun valid?}
    K -- Tidak --> F
    K -- Ya --> L[Konfirmasi order: ringkasan produk + harga]
    L --> M[Submit POST /api/orders]
    M --> N[Order dibuat, status: pending]
    N --> O[Redirect ke halaman pembayaran Midtrans]
```

**Catatan & Implementasi Aktual:**
- Validasi akun game (`POST /api/games/{game}/validate-account` dengan parameter numerik `{game}`, dilindungi `auth:sanctum`) saat ini masih bersifat **format-only / MVP stub** (`OrderService::validateGameAccount()` mengembalikan placeholder `Player_` + 4 karakter terakhir), bukan verifikasi live ke server publisher game.
- Endpoint detail game publik menggunakan parameter **`{slug}`** (`GET /api/games/{slug}`), bukan ID numerik; sedangkan daftar produk dapat diakses melalui `GET /api/games/{slug}` atau `GET /api/products`.
- Pada frontend Next.js, route checkout aktual adalah **`/checkout`** (menggunakan query parameter `?game=<slug>&product=<id>`), bukan `/checkout/[productId]`.
- Harga yang ditampilkan di layar konfirmasi harus sama dengan `price_snapshot` yang disimpan di tabel `orders` — tidak mengikuti perubahan `products.price` setelah order dibuat.

---

## 3. Flow Customer — Pembayaran

```mermaid
flowchart TD
    A[Order dibuat, status: pending] --> B[Sistem membuat transaksi ke Midtrans Sandbox]
    B --> C[Customer diarahkan ke halaman/pop-up pembayaran Midtrans]
    C --> D[Customer pilih metode & bayar]
    D --> E[Midtrans memproses pembayaran]
    E --> F[Midtrans kirim webhook ke POST /api/webhooks/payment]
    F --> G[Backend catat payload ke payment_webhook_logs]
    G --> H{Sudah pernah diproses?}
    H -- Ya, duplikat --> I[Abaikan, cukup catat log]
    H -- Belum --> J{Signature valid?}
    J -- Tidak --> K[Tolak, catat sebagai invalid]
    J -- Ya --> L[Update payments.status]
    L --> M{Status settlement?}
    M -- Ya --> N[Order status → paid]
    M -- Tidak, expire/cancel/deny --> O[Order status → failed/expired]
    N --> P[Dispatch job top-up ke queue]
```

**Catatan & Implementasi Aktual:**
- Entitas **`Order`**, **`Payment`**, dan **`TopUpTransaction`** dipisahkan secara tegas dengan urutan database lock `Order → Payment → TopUpTransaction`.
- Langkah G–H adalah mekanisme idempotency terhadap retry Midtrans.
- `payments.status` menggunakan enum internal `PaymentStatus` (`pending`, `paid`, `challenged`, `failed`, `cancelled`, `expired`, `refunded`) hasil pemetaan `PaymentStatus::fromMidtrans()`, bukan status mentah Midtrans (`settlement`, `deny`, `expire`, `cancel`) yang disimpan pada `payments.provider_status`.
- **Pembayaran `PAID` tidak otomatis berarti fulfillment `SUCCESS`:** konfirmasi `PAID` pada webhook (`POST /api/webhooks/payment`) atau rekonsiliasi hanya mendispatch job `ProcessTopUp` ke queue (`QUEUE_CONNECTION=database`).
- Customer di client Next.js melakukan polling berkala (setiap 3 detik, maksimal 2 menit untuk status transisional) atau refresh manual pada halaman `/payment/[orderId]` dan `/orders/[id]`.

---

## 4. Flow Sistem — Proses Top-Up (Background Job)

```mermaid
flowchart TD
    A[Job top-up di-dispatch setelah order status: paid] --> B[Job berjalan di queue]
    B --> C[Panggil TopUpProviderInterface]
    C --> D[MockTopUpProvider memproses]
    D --> E{Hasil simulasi}
    E -- success --> F[top_up_transactions.status = success]
    E -- pending --> G[Job dijadwalkan ulang / dicek lagi nanti]
    E -- failed --> H[top_up_transactions.status = failed]
    E -- expired --> I[top_up_transactions.status = failed, catat sebagai expired]
    F --> J[orders.status = success]
    H --> K[orders.status = failed]
    I --> K
```

**Catatan & Implementasi Aktual:**
- Proses ini berjalan asynchronous lewat Laravel Queue (`ProcessTopUp` pada `QUEUE_CONNECTION=database`), tidak memblokir response pembayaran.
- **Outcome aktual `MockTopUpProvider`:** Hanya memiliki outcome **`success`, `pending`, dan `failed`** (mode: `always_success`, `always_pending`, `always_failed`, `random`). Outcome **`expired` pada diagram MVP di atas tidak tersedia** di `MockTopUpProvider` maupun di `top_up_transactions.status`.
- **Status aktual `top_up_transactions.status`:** `pending`, `in_flight`, `reconciling`, `success`, `failed`. Apabila provider mengembalikan `pending` atau terjadi error non-definitif saat submit, transaksi ditandai sebagai **`reconciling`** dengan `reconciliation_required = true` untuk mencegah double submission; pemulihan aman dijalankan lewat `TopUpRecoveryService` (`php artisan topups:recover`).
- **Transparansi Simulasi Demo:** Fulfillment demo melalui `MockTopUpProvider` bersifat simulasi (`sleep(1)`, tanpa pengiriman item atau kode voucher asli). API response (`OrderResource`, `AdminOrderResource`, `AdminTopUpResource`) menyertakan `is_simulated` (`boolean`) dan `environment` (`"demo" | null`).

---

## 5. Flow Customer — Melihat Riwayat Transaksi

```mermaid
flowchart TD
    A[Menu Riwayat Transaksi] --> B[GET /api/orders]
    B --> C[Tampilkan list order milik user, terbaru di atas]
    C --> D[Pilih salah satu order]
    D --> E[GET /api/orders/id]
    E --> F[Tampilkan detail: produk, harga, status, waktu]
```

---

## 6. Flow Admin — Kelola Game & Produk

```mermaid
flowchart TD
    A[Login sebagai admin] --> B[Dashboard Admin]
    B --> C[Menu Kelola Game]
    C --> D[Tambah/Edit/Nonaktifkan game]
    B --> E[Menu Kelola Produk]
    E --> F[Pilih game]
    F --> G[Tambah/Edit/Nonaktifkan produk & harga]
```

---

## 7. Flow Admin — Monitoring Transaksi

```mermaid
flowchart TD
    A[Dashboard Admin] --> B[Menu Transaksi]
    B --> C[Lihat semua order, filter by status]
    C --> D[Pilih satu order]
    D --> E[Lihat detail: data payment, data top_up_transactions, log webhook terkait]
    E --> F{Perlu tindakan manual?}
    F -- Ya, mis. top-up gagal terus --> G[Admin proses manual / retry]
    F -- Tidak --> H[Selesai, hanya monitoring]
```

> **Catatan Implementasi Aktual (Admin Panel & Operasional):**
> - Frontend Admin Panel telah mengimplementasikan **8 halaman** (`/admin`, `/admin/games`, `/admin/products`, `/admin/orders`, `/admin/payments`, `/admin/top-ups`, `/admin/users`, `/admin/audit-logs`).
> - Seluruh endpoint Admin untuk Orders, Payments, Top-Ups, Users, dan Audit Logs di backend bersifat **strictly read-only** (tanpa tombol blind retry di UI). Penanganan transaksi bermasalah dilakukan secara aman lewat Artisan CLI (`php artisan payments:reconcile`, `php artisan topups:recover`, dan `php artisan orders:expire-unpaid`).

---

## 8. Ringkasan Endpoint MVP & Kategori Endpoint Aktual

### 8.1 Ringkasan Endpoint Flow Inti (MVP → Aktual)

| Flow | Endpoint Utama | Catatan Implementasi Aktual |
|---|---|---|
| Register/Login | `POST /api/auth/register`, `POST /api/auth/login` | Mengembalikan Sanctum Bearer token (plus `POST /api/auth/logout`, forgot/reset password, verifikasi email) |
| Lihat game & produk | `GET /api/games`, `GET /api/games/{slug}`, `GET /api/products` | Endpoint detail game menggunakan parameter **`{slug}`** |
| Validasi akun | `POST /api/games/{game}/validate-account` | Dilindungi `auth:sanctum`; `{game}` numerik; saat ini format-only / MVP stub |
| Buat & lihat order | `POST /api/orders`, `GET /api/orders`, `GET /api/orders/{order}`, `POST /api/orders/{order}/cancel` | Dilindungi `auth:sanctum` + policy pemilik order, `expires_at` otomatis, serta pembatalan manual terproteksi |
| Inisiasi pembayaran | `POST /api/payments` | Mengembalikan Snap token Midtrans Sandbox (idempoten untuk token aktif/in-flight) |
| Webhook pembayaran | `POST /api/webhooks/payment` | Webhook server-to-server Midtrans Sandbox |

### 8.2 Kategori Endpoint Aktual Tambahan (`routes/api.php`)

| Kategori | Prefix / Route | Middleware & Catatan |
|---|---|---|
| Profil User | `GET /api/me`, `PUT /api/profile`, `PUT /api/profile/password` | `auth:sanctum` + dedicated rate limiters |
| Callback Top-Up IAK *(Isolated)* | `POST /api/webhooks/topup/iak` | Event inbox IAK Sandbox (`throttle:webhooks`), **nonaktif secara default** (`IAK_CALLBACK_ENABLED=false`) |
| Admin Dashboard & Catalog | `/api/admin/dashboard`, `/api/admin/games*`, `/api/admin/products*`, `/api/admin/provider-mappings*` | `auth:sanctum`, `admin`, `throttle:admin` (`provider-mappings` saat ini hanya API backend) |
| Admin Monitoring *(Read-Only)* | `/api/admin/orders*`, `/api/admin/payments*`, `/api/admin/top-ups*`, `/api/admin/users*`, `/api/admin/audit-logs` | `auth:sanctum`, `admin`, `throttle:admin` |