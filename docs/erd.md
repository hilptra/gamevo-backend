# Entity Relationship Diagram (ERD)

> **Catatan Schema & Status Portfolio:**
> - Dokumen ini menggambarkan struktur schema database aktual berdasarkan **22 file migration** di `database/migrations/` pada repository `topup-game-backend` (**16 tabel domain/operasional** pada diagram ERD + **8 tabel infrastruktur Laravel/Sanctum** + tabel `migrations` = **25 tabel**).
> - Target status portfolio saat ini: **`READY FOR PORTFOLIO DEMONSTRATION WITH LIMITATIONS`** (Midtrans Sandbox + `MockTopUpProvider`; belum production-ready).
> - Lihat juga [README Backend](../README.md) dan [PostgreSQL Backup & Recovery Runbook](DATABASE_BACKUP_RECOVERY.md).

---

## 1. Diagram Relasi (16 Tabel Domain)

Diagram berikut hanya menggambarkan relasi yang didukung langsung oleh **database foreign key constraint** pada migration aktual. Relasi logis non-FK (seperti `admin_audit_logs.(target_type, target_id)`, `payment_webhook_logs`, dan korelasi `top_up_callback_logs`) dijelaskan pada bagian detail tabel.

```mermaid
erDiagram
    USERS ||--o{ ORDERS : "membuat"
    USERS ||--o{ ADMIN_AUDIT_LOGS : "mencatat"
    GAMES ||--o{ PRODUCTS : "memiliki"
    GAMES ||--o{ GAME_PLATFORM : "memiliki"
    PLATFORMS ||--o{ GAME_PLATFORM : "terhubung"
    GAMES ||--o{ GAME_GENRE : "memiliki"
    GENRES ||--o{ GAME_GENRE : "terhubung"
    GAMES ||--o{ GAME_TAG : "memiliki"
    TAGS ||--o{ GAME_TAG : "terhubung"
    PRODUCTS ||--o{ ORDERS : "dipesan"
    PRODUCTS ||--o{ PRODUCT_PROVIDER_MAPPINGS : "dipetakan"
    ORDERS ||--o{ PAYMENTS : "dibayar"
    ORDERS ||--o| TOP_UP_TRANSACTIONS : "diproses"

    USERS {
        bigint id PK
        string name
        string email UK
        enum role
        timestamp email_verified_at
        string password
        string remember_token
        timestamp created_at
        timestamp updated_at
    }

    GAMES {
        bigint id PK
        string name
        string slug UK
        string thumbnail
        boolean requires_server_id
        boolean is_active
        timestamp created_at
        timestamp updated_at
    }

    PLATFORMS {
        bigint id PK
        string name
        string slug UK
        integer sort_order
        boolean is_active
        timestamp created_at
        timestamp updated_at
    }

    GENRES {
        bigint id PK
        string name
        string slug UK
        integer sort_order
        boolean is_active
        timestamp created_at
        timestamp updated_at
    }

    TAGS {
        bigint id PK
        string name
        string slug UK
        integer sort_order
        boolean is_active
        timestamp created_at
        timestamp updated_at
    }

    GAME_PLATFORM {
        bigint game_id PK,FK
        bigint platform_id PK,FK
    }

    GAME_GENRE {
        bigint game_id PK,FK
        bigint genre_id PK,FK
    }

    GAME_TAG {
        bigint game_id PK,FK
        bigint tag_id PK,FK
    }

    PRODUCTS {
        bigint id PK
        bigint game_id FK
        string name
        decimal price
        decimal base_price
        string product_type
        boolean is_active
        integer sort_order
        timestamp created_at
        timestamp updated_at
    }

    PRODUCT_PROVIDER_MAPPINGS {
        bigint id PK
        bigint product_id FK
        string provider
        string provider_product_code
        string provider_game_code
        char provider_currency
        decimal provider_cost
        json account_rules
        integer priority
        boolean is_active
        timestamp created_at
        timestamp updated_at
    }

    ORDERS {
        bigint id PK
        string order_number UK
        bigint user_id FK
        bigint product_id FK
        string game_account_id
        string game_server_id
        string product_name_snapshot
        decimal price_snapshot
        string status
        timestamp expires_at
        timestamp cancelled_at
        string cancellation_reason
        timestamp created_at
        timestamp updated_at
    }

    PAYMENTS {
        bigint id PK
        bigint order_id FK
        integer attempt_number
        string payment_method
        string midtrans_order_id UK
        string midtrans_transaction_id
        string snap_token
        timestamp snap_requested_at
        timestamp snap_expires_at
        timestamp snap_session_expires_at
        decimal amount
        string status
        string provider_status
        string fraud_status
        timestamp paid_at
        timestamp created_at
        timestamp updated_at
    }

    TOP_UP_TRANSACTIONS {
        bigint id PK
        bigint order_id FK,UK
        string provider
        string provider_reference_id
        string idempotency_key UK
        string status
        json request_payload
        json response_payload
        integer attempt_count
        timestamp submitted_at
        boolean reconciliation_required
        timestamp created_at
        timestamp updated_at
    }

    ADMIN_AUDIT_LOGS {
        bigint id PK
        bigint admin_user_id FK
        string action
        string target_type
        bigint target_id
        string description
        json metadata
        string ip_address
        string user_agent
        timestamp created_at
    }

    PAYMENT_WEBHOOK_LOGS {
        bigint id PK
        string source
        json payload
        boolean signature_valid
        boolean processed
        timestamp processed_at
        timestamp created_at
    }

    TOP_UP_CALLBACK_LOGS {
        bigint id PK
        string provider
        string ref_id
        string provider_reference_id
        json payload
        char payload_fingerprint
        boolean signature_valid
        string source_ip
        boolean processed
        string outcome
        timestamp received_at
        timestamp created_at
        timestamp updated_at
    }
```

---

## 2. Detail Tabel Domain (16 Tabel)

### 2.1 Core Users & Catalog

#### `users`
| Kolom | Tipe | Constraint & Default | Keterangan |
|---|---|---|---|
| `id` | `bigint` | PK, auto increment | |
| `name` | `string` | not null | |
| `email` | `string` | unique, not null | Ditambah functional unique index `users_email_lower_trim_unique` pada `LOWER(TRIM(email))` (PostgreSQL & SQLite) |
| `role` | `enum('customer','admin')` | default `'customer'` | Ditambahkan pada migration `2026_09_24_083136_add_role_to_users_table` |
| `email_verified_at` | `timestamp` | nullable | |
| `password` | `string` | not null | Di-hash |
| `remember_token` | `string` | nullable | |
| `created_at` / `updated_at` | `timestamp` | nullable | Index komposit `users_created_at_id_index (created_at, id)` |

#### `games`
| Kolom | Tipe | Constraint & Default | Keterangan |
|---|---|---|---|
| `id` | `bigint` | PK | |
| `name` | `string` | not null | |
| `slug` | `string` | unique, not null | Digunakan untuk lookup route publik `GET /api/games/{slug}` |
| `thumbnail` | `string` | nullable | |
| `requires_server_id` | `boolean` | default `false` | Menentukan apakah order wajib mengisi `game_server_id` |
| `is_active` | `boolean` | default `true` | |
| `created_at` / `updated_at` | `timestamp` | nullable | |

#### `products`
| Kolom | Tipe | Constraint & Default | Keterangan |
|---|---|---|---|
| `id` | `bigint` | PK | |
| `game_id` | `bigint` | FK → `games.id`, `cascade on delete` | |
| `name` | `string` | not null | |
| `price` | `decimal(12,2)` | not null | Harga jual aktif |
| `base_price` | `decimal(12,2)` | nullable | Harga modal |
| `product_type` | `string(32)` | not null, default `'currency'` | CHECK constraint PostgreSQL dari `ProductType::values()` (`currency`, `membership`, `wallet_balance`); terindex di `products_product_type_index` |
| `is_active` | `boolean` | default `true` | |
| `sort_order` | `integer` | default `0` | Index `products_game_active_sort_index` dan `products_game_active_type_sort_index` |
| `created_at` / `updated_at` | `timestamp` | nullable | |

### 2.2 Taxonomy & Pivot Tables (`2026_12_13_000002_create_catalog_metadata_tables`)

#### `platforms`, `genres`, `tags`
Ketiganya memiliki struktur identik:

| Kolom | Tipe | Constraint & Default | Keterangan |
|---|---|---|---|
| `id` | `bigint` | PK | |
| `name` | `string` | not null | |
| `slug` | `string` | unique, not null | |
| `sort_order` | `integer` | default `0` | Index komposit `<table_name>_active_sort_index (is_active, sort_order)` |
| `is_active` | `boolean` | default `true` | |
| `created_at` / `updated_at` | `timestamp` | nullable | |

#### `game_platform`, `game_genre`, `game_tag`
| Tabel Pivot | Kolom 1 | Kolom 2 | Primary Key & Index |
|---|---|---|---|
| `game_platform` | `game_id` (FK → `games.id`, `cascade`) | `platform_id` (FK → `platforms.id`, `cascade`) | PK `(game_id, platform_id)`, index `(platform_id, game_id)` |
| `game_genre` | `game_id` (FK → `games.id`, `cascade`) | `genre_id` (FK → `genres.id`, `cascade`) | PK `(game_id, genre_id)`, index `(genre_id, game_id)` |
| `game_tag` | `game_id` (FK → `games.id`, `cascade`) | `tag_id` (FK → `tags.id`, `cascade`) | PK `(game_id, tag_id)`, index `(tag_id, game_id)` |

### 2.3 Provider Mapping

#### `product_provider_mappings`
| Kolom | Tipe | Constraint & Default | Keterangan |
|---|---|---|---|
| `id` | `bigint` | PK | |
| `product_id` | `bigint` | FK → `products.id`, `restrict on delete` | |
| `provider` | `string(64)` | not null | Nama provider (mis. `iak`) |
| `provider_product_code` | `string(100)` | not null | SKU/kode produk di provider |
| `provider_game_code` | `string(64)` | nullable | |
| `provider_currency` | `char(3)` | default `'IDR'` | |
| `provider_cost` | `decimal(12,2)` | nullable | |
| `account_rules` | `json` | nullable | Aturan format akun provider |
| `priority` | `unsignedSmallInteger` | default `1` | |
| `is_active` | `boolean` | default `false` | Selalu dibuat nonaktif (`false`) saat create; aktivasi lewat endpoint status khusus |
| `created_at` / `updated_at` | `timestamp` | nullable | |

Constraint & Index tambahan:
- Unique `(product_id, provider)` (`product_provider_mappings_product_provider_unique`).
- Index `(provider, is_active, product_id)` (`product_provider_mappings_provider_active_product_index`).

### 2.4 Transaksi: `orders`, `payments`, `top_up_transactions`

#### `orders`
| Kolom | Tipe | Constraint & Default | Keterangan |
|---|---|---|---|
| `id` | `bigint` | PK | |
| `order_number` | `string` | unique, not null | Mis. `ORD-20260923-0001` |
| `user_id` | `bigint` | FK → `users.id`, `restrict on delete` | Melindungi histori transaksi agar user tidak bisa dihapus sembarangan |
| `product_id` | `bigint` | FK → `products.id`, `restrict on delete` | Melindungi histori transaksi agar produk tidak bisa dihapus sembarangan |
| `game_account_id` | `string` | not null | User ID akun game tujuan |
| `game_server_id` | `string` | nullable | Wajib jika `games.requires_server_id = true` |
| `product_name_snapshot` | `string` | not null | Snapshot nama produk saat order dibuat |
| `price_snapshot` | `decimal(12,2)` | not null | Snapshot harga terkunci saat order dibuat |
| `status` | `string(32)` | default `'pending'` | CHECK constraint PostgreSQL (`2026_12_18_000001`): `'pending'`, `'paid'`, `'processing'`, `'success'`, `'failed'`, `'expired'`, `'cancelled'` |
| `expires_at` | `timestamp` | nullable | Batas waktu pembayaran server-side saat order dibuat (`2026_12_18_000001`) |
| `cancelled_at` | `timestamp` | nullable | Timestamp saat order dibatalkan oleh customer (`2026_12_18_000001`) |
| `cancellation_reason` | `string(64)` | nullable | Alasan pembatalan (mis. `customer_cancelled`) |
| `created_at` / `updated_at` | `timestamp` | nullable | Index: `orders_user_created_at_index`, `orders_status_index`, `orders_status_expires_at_index`, `orders_created_at_id_index`, `orders_status_created_at_id_index` |

#### `payments`
| Kolom | Tipe | Constraint & Default | Keterangan |
|---|---|---|---|
| `id` | `bigint` | PK | |
| `order_id` | `bigint` | FK → `orders.id`, `cascade on delete` | Index `payments_order_id_index` |
| `attempt_number` | `unsignedInteger` | not null, default `1` | Unique bersama `order_id`: `payments_order_attempt_unique` |
| `payment_method` | `string` | nullable | |
| `midtrans_order_id` | `string` | unique, not null | |
| `midtrans_transaction_id` | `string` | nullable | |
| `snap_token` | `string` | nullable | |
| `snap_requested_at` | `timestamp` | nullable | Mendukung deteksi in-flight / uncertain Snap request |
| `snap_expires_at` | `timestamp` | nullable | Deadline window reuse token lokal |
| `snap_session_expires_at` | `timestamp` | nullable | Estimasi deadline sesi eksternal Midtrans Snap (`2026_12_19_000001`) untuk grace window auto-expiration |
| `amount` | `decimal(12,2)` | not null | |
| `status` | `string(32)` | not null, default `'pending'` | CHECK constraint PostgreSQL sesuai `PaymentStatus` (`pending`, `paid`, `challenged`, `failed`, `cancelled`, `expired`, `refunded`) |
| `provider_status` | `string(32)` | nullable | Status mentah gateway / lifecycle Snap (mis. `settlement`, `requesting_snap`, `snap_uncertain`, `gateway_error`, `late_settlement_requires_review`) |
| `fraud_status` | `string(32)` | nullable | Fraud status dari Midtrans (`accept`, `challenge`, `deny`) |
| `paid_at` | `timestamp` | nullable | |
| `created_at` / `updated_at` | `timestamp` | nullable | Index: `payments_created_at_id_index`, `payments_status_created_at_id_index`, dan partial unique index `payments_one_active_per_order_unique` (`WHERE status IN ('pending', 'paid', 'challenged')`) |

#### `top_up_transactions`
| Kolom | Tipe | Constraint & Default | Keterangan |
|---|---|---|---|
| `id` | `bigint` | PK | |
| `order_id` | `bigint` | FK → `orders.id`, `cascade on delete`, **UNIQUE** | `top_up_transactions_order_id_unique` menjamin paling banyak 1 record `top_up_transactions` per `order` |
| `provider` | `string` | not null | Mis. `mock` |
| `provider_reference_id` | `string` | nullable | ID referensi transaksi dari provider |
| `idempotency_key` | `string(64)` | nullable, **UNIQUE** | `top_up_transactions_idempotency_key_unique` |
| `status` | `string(32)` | not null, default `'pending'` | CHECK constraint PostgreSQL: `pending`, `in_flight`, `reconciling`, `success`, `failed` |
| `request_payload` | `json` | nullable | |
| `response_payload` | `json` | nullable | Menyimpan metadata simulasi (`is_simulated`, `environment`) saat diproses `MockTopUpProvider` |
| `attempt_count` | `integer` | default `0` | |
| `submitted_at` | `timestamp` | nullable | Penanda klaim submission ke provider |
| `reconciliation_required` | `boolean` | default `false` | Menandai kebutuhan rekonsiliasi/inquiry sebelum atau menggantikan retry; index `(status, reconciliation_required)` |
| `created_at` / `updated_at` | `timestamp` | nullable | Index `top_up_tx_created_at_id_index (created_at, id)` |

### 2.5 Audit Logs, Webhook Logs, & Callback Inbox

#### `admin_audit_logs`
| Kolom | Tipe | Constraint & Default | Keterangan |
|---|---|---|---|
| `id` | `bigint` | PK | |
| `admin_user_id` | `bigint` | FK → `users.id`, `restrict on delete` | Aktor admin yang melakukan aksi |
| `action` | `string(100)` | not null | Index `admin_audit_logs_action_index` |
| `target_type` | `string(100)` | nullable | Referensi target logis (non-FK polymorphic) |
| `target_id` | `unsignedBigInteger` | nullable | Index `(target_type, target_id)` |
| `description` | `string(255)` | nullable | |
| `metadata` | `json` | nullable | Data before/after tersanitasi |
| `ip_address` | `string(45)` | nullable | |
| `user_agent` | `string(512)` | nullable | |
| `created_at` | `timestamp` | `useCurrent()` | Append-only (`UPDATED_AT = null`); index `(admin_user_id, created_at)` dan `(created_at, id)` |

#### `payment_webhook_logs`
| Kolom | Tipe | Constraint & Default | Keterangan |
|---|---|---|---|
| `id` | `bigint` | PK | |
| `source` | `string` | default `'midtrans'` | Tidak memiliki DB FK ke `payments`/`orders` |
| `payload` | `json` | not null | Raw payload webhook untuk idempotency & audit |
| `signature_valid` | `boolean` | default `false` | |
| `processed` | `boolean` | default `false` | |
| `processed_at` | `timestamp` | nullable | |
| `created_at` | `timestamp` | `useCurrent()` | Append-only (`UPDATED_AT = null`) |

#### `top_up_callback_logs`
| Kolom | Tipe | Constraint & Default | Keterangan |
|---|---|---|---|
| `id` | `bigint` | PK | Durable event inbox terisolasi untuk callback IAK Sandbox (`POST /api/webhooks/topup/iak`, nonaktif by default); tidak memiliki DB FK agar penerimaan log terisolasi dan berkorelasi logis melalui `(provider, ref_id)` dengan `top_up_transactions.idempotency_key` |
| `provider` | `string(64)` | not null | |
| `ref_id` | `string(64)` | nullable | Index `(provider, ref_id)` |
| `provider_reference_id` | `string(64)` | nullable | |
| `payload` | `json` | not null | |
| `payload_fingerprint` | `char(64)` | not null | SHA-256 fingerprint untuk deteksi duplikat/replay; index `(provider, ref_id, payload_fingerprint)` |
| `signature_valid` | `boolean` | default `false` | |
| `source_ip` | `string(45)` | nullable | |
| `processed` | `boolean` | default `false` | |
| `outcome` | `string(64)` | nullable | Index `(outcome, received_at)` |
| `received_at` | `timestamp` | not null | |
| `created_at` / `updated_at` | `timestamp` | nullable | |

---

## 3. Dokumentasi Status & Enum Aktual

### 3.1 `products.product_type` (`App\Enums\ProductType`)
Nilai yang valid: `currency`, `membership`, `wallet_balance`.

### 3.2 `orders.status`
Nilai valid kolom `orders.status` (`string(32)`, dikunci CHECK constraint PostgreSQL `orders_status_check` pada `2026_12_18_000001_add_expiration_and_cancellation_to_orders_table.php`): `pending`, `paid`, `processing`, `success`, `failed`, `expired`, `cancelled`.

### 3.3 `payments.status` (`App\Enums\PaymentStatus`) vs Status Midtrans
Status internal `payments.status` **berbeda** dengan nilai mentah `transaction_status` dari Midtrans.

- **Status internal `payments.status` (`App\Enums\PaymentStatus`):**
  `pending`, `paid`, `challenged`, `failed`, `cancelled`, `expired`, `refunded`.
  - Nilai aktif (`isActive()`): `pending`, `paid`, `challenged` (maksimal 1 per order lewat `payments_one_active_per_order_unique`).
  - Nilai terminal (`isTerminal()`): `failed`, `cancelled`, `expired`, `refunded`.
  - Nilai `settlement`, `deny`, `expire`, `cancel` **bukan** nilai enum internal `payments.status` (migrasi awal sudah dikonversi dan dikunci melalui CHECK constraint pada `2026_12_10_000001_harden_payments_and_add_indexes.php`).
- **Status gateway mentah (`payments.provider_status` & `payments.fraud_status`):**
  - `PaymentStatus::fromMidtrans()` memetakan `transaction_status` + `fraud_status` dari Midtrans ke `PaymentStatus`:
    - `'pending'`, `'authorize'` → `pending`
    - `'settlement'` → `paid`
    - `'capture'` + `fraud_status`: `'accept'` → `paid`, `'challenge'` → `challenged`, `'deny'` → `failed`
    - `'deny'` → `failed`
    - `'cancel'` → `cancelled`
    - `'expire'` → `expired`
    - `'refund'`, `'partial_refund'` → `refunded`
  - Selain status Midtrans, `provider_status` juga mencatat status lifecycle pembuatan Snap (`requesting_snap`, `snap_uncertain`, `gateway_error`).

### 3.4 `top_up_transactions.status`
Nilai valid (dikunci CHECK constraint `2026_12_10_000002_harden_payment_and_topup_concurrency.php`):
- `pending` — Siap diklaim untuk eksekusi awal.
- `in_flight` — Sedang diklaim/dikirim ke provider oleh worker (`submitted_at` terisi).
- `reconciling` — Hasil belum pasti / provider merespons `pending` atau error non-definitif (`reconciliation_required = true`); **tidak boleh** di-blind-retry.
- `success` — Fulfillment berhasil (pada mode demo via `MockTopUpProvider`, ini adalah simulasi).
- `failed` — Gagal definitif (`TopUpPreSubmissionException`, `TopUpProviderRejectedException`, atau hasil `failed`).

---

## 4. Tabel Infrastruktur Laravel & Sanctum (Di Luar Diagram Domain)

Selain 16 tabel domain di atas, migration repository juga mendefinisikan **8 tabel infrastruktur Laravel/Sanctum** (plus tabel `migrations` milik Laravel = total **25 tabel** di schema database):

| Tabel | Sumber Migration | Fungsi |
|---|---|---|
| `password_reset_tokens` | `0001_01_01_000000_create_users_table.php` + `2026_12_13_000001` | Token reset password (`email` PK + unique index `LOWER(TRIM(email))`) |
| `sessions` | `0001_01_01_000000_create_users_table.php` | Session store Laravel |
| `cache`, `cache_locks` | `0001_01_01_000001_create_cache_table.php` | Cache & atomic lock driver database |
| `jobs`, `job_batches`, `failed_jobs` | `0001_01_01_000002_create_jobs_table.php` | Queue worker database (`ProcessTopUp` dan `VerifyEmailQueuedNotification`) serta pencatatan job gagal |
| `personal_access_tokens` | `2026_09_23_122142_create_personal_access_tokens_table.php` | Token autentikasi Bearer Laravel Sanctum (`morphs('tokenable')`) |
