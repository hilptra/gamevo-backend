# TopUp Game — PostgreSQL Backup & Recovery Runbook

> **Status Dokumen:** Prosedur operasional dan referensi backup/restore **belum dijalankan otomatis** oleh scheduler/cron. Gunakan seluruh perintah di bawah hanya pada environment yang diotorisasi dan **jangan pernah** menjalankan restore ke database aplikasi aktif secara langsung tanpa proses isolasi dan validasi terlebih dahulu.

---

## 1. Purpose and Scope

Dokumen ini menetapkan prosedur operasional untuk:
- Logical backup database PostgreSQL **TopUp Game** menggunakan `pg_dump`.
- Kebijakan retensi (*retention policy*) yang direkomendasikan.
- Verifikasi integritas file backup.
- Restore terisolasi ke database terpisah dan checklist validasi data.
- Penanganan insiden pemulihan (*recovery procedure*) dan pengamanan artefak backup.

---

## 2. PostgreSQL Environment Assumptions

Berdasarkan `config/database.php`, `.env.example`, dan audit PostgreSQL proyek:
- **Database engine:** PostgreSQL `14+` (environment development lokal tervalidasi pada `PostgreSQL 14.5`).
- **Schema aktif:** `public` (`search_path = 'public'`), encoding `UTF8`.
- **Extensions:** `plpgsql` (standar). Tidak ada extension pihak ketiga seperti `pg_trgm` yang aktif saat ini.
- **Tabel domain & operasional aplikasi (16 tabel):** `users`, `games`, `platforms`, `genres`, `tags`, `game_platform`, `game_genre`, `game_tag`, `products`, `product_provider_mappings`, `orders`, `payments`, `top_up_transactions`, `payment_webhook_logs`, `top_up_callback_logs`, `admin_audit_logs`.
- **Tabel infrastruktur Laravel & Sanctum (9 tabel termasuk `migrations`):** `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `personal_access_tokens`, `migrations`.
- **Hirarki dependensi foreign key:** `users → orders / admin_audit_logs`, `games → products → product_provider_mappings / orders`, `games ↔ game_platform / game_genre / game_tag`, serta `orders → payments / top_up_transactions`. Backup logis `pg_dump -Fc` mengambil snapshot seluruh schema secara atomik sehingga dependensi FK tetap konsisten (lihat juga [erd.md](erd.md)).

---

## 3. Backup Strategy

### A. Format Utama: PostgreSQL Custom Format (`-Fc`)
- **Pilihan utama:** Custom format (`pg_dump -Fc`).
- **Alasan:**
  - Terkompresi secara default sehingga ukuran file lebih kecil.
  - Mendukung inspeksi isi arsip sebelum restore melalui `pg_restore --list`.
  - Mendukung selective restore dan opsi `--no-owner` / `--no-acl` untuk pemetaan privilege di environment berbeda.
- **Alternatif plain SQL (`-Fp`):** Hanya digunakan untuk inspeksi diff/schema manual yang sangat spesifik; tidak direkomendasikan sebagai arsip utama karena ukuran lebih besar dan tidak mendukung `pg_restore --list`.

### B. Scope Backup
Backup mencakup seluruh database aplikasi (`schema`, `data`, `indexes`, `constraints`, dan nilai `SEQUENCE` saat snapshot). Pastikan versi `pg_dump`/`pg_restore` minimal sama atau lebih baru daripada versi server PostgreSQL target.

---

## 4. Backup Commands (Tanpa Credential Inline)

Jangan pernah menuliskan password langsung pada argumen command line atau menyimpannya di script Git. Gunakan file `.pgpass` (`chmod 0600 ~/.pgpass` pada Linux/macOS atau `%APPDATA%\postgresql\pgpass.conf` pada Windows) dengan format:

```text
<db_host>:<db_port>:<db_name>:<db_user>:<db_password>
```

### Perintah Logical Backup (`pg_dump -Fc`)
```bash
pg_dump \
  --host=<db_host> \
  --port=<db_port> \
  --username=<db_user> \
  --dbname=<db_name> \
  --format=custom \
  --no-password \
  --verbose \
  --file="<backup_directory>/<db_name>_<timestamp>.dump"
```

- Gunakan `<timestamp>` berformat ISO/UTC, misalnya `20261217T020000Z`.
- Simpan di `<backup_directory>` **di luar** direktori repository Git dan di luar webroot (`public/`).

---

## 5. Retention Policy (Rekomendasi Awal)

> **Catatan:** Kebijakan berikut adalah **rekomendasi target awal** dan **belum diotomasi** dengan cron/script penghapusan.

| Tier | Frekuensi | Retensi yang Direkomendasikan | Catatan |
|---|---|---|---|
| **Daily** | Setiap hari (di luar jam puncak) | `7`–`14` hari | Pemulihan cepat insiden operasional harian |
| **Weekly** | 1× per minggu (mis. Minggu dini hari) | `4` minggu | Menangkap regresi data yang terlambat terdeteksi |
| **Monthly** | 1× per bulan | `3`–`6` bulan | Arsip audit & historis jangka menengah |

Ketentuan pendukung:
- **Storage separation:** Salin arsip backup ke storage terpisah (off-host / object storage terenkripsi), bukan hanya pada disk server database utama.
- **Encryption at rest & permissions:** Enkripsi arsip backup saat disimpan dan batasi izin file (`chmod 0600` untuk file dump).
- **Monitoring:** Pantau sisa ruang disk `<backup_directory>` dan siapkan alerting apabila job backup gagal atau ukuran file turun drastis secara tidak wajar.

---

## 6. Integrity Verification

Setiap file backup wajib diverifikasi **segera setelah dibuat**:

```bash
# 1. Pastikan file ada dan ukurannya > 0 byte
ls -lh "<backup_directory>/<db_name>_<timestamp>.dump"

# 2. Catat checksum SHA-256
sha256sum "<backup_directory>/<db_name>_<timestamp>.dump" > "<backup_directory>/<db_name>_<timestamp>.dump.sha256"

# 3. Uji keterbacaan arsip custom-format tanpa menulis ke database
pg_restore --list "<backup_directory>/<db_name>_<timestamp>.dump" > /dev/null
```

> **Peringatan Penting:** `pg_restore --list` hanya membuktikan arsip custom-format dapat dibaca, **belum membuktikan** seluruh constraint, sequence, atau data berhasil direstore. Uji restore ke database terpisah tetap wajib dilakukan secara berkala.

---

## 7. Isolated Restore Procedure (Ke Database Terpisah)

**Aturan Wajib:**
- Jangan pernah mengarahkan `pg_restore` ke `<db_name>` produksi/aktif.
- Selalu gunakan database tujuan terpisah `<restore_db_name>` (mis. `topup_game_restore_verify`).
- Hindari penggunaan `--clean` atau `--create` secara otomatis pada database aktif karena berisiko menimpa object atau database yang sedang berjalan.

### Langkah Restore Terisolasi

1. **Pastikan target adalah database kosong terpisah:**
   ```bash
   createdb \
     --host=<db_host> \
     --port=<db_port> \
     --username=<db_user> \
     --encoding=UTF8 \
     "<restore_db_name>"
   ```
2. **Verifikasi nama database target:** Pastikan `<restore_db_name>` bukan database aplikasi aktif.
3. **Jalankan `pg_restore` ke database terpisah:**
   ```bash
   pg_restore \
     --host=<db_host> \
     --port=<db_port> \
     --username=<db_user> \
     --dbname="<restore_db_name>" \
     --no-owner \
     --no-acl \
     --exit-on-error \
     --verbose \
     "<backup_directory>/<db_name>_<timestamp>.dump"
   ```
   - `--no-owner` dan `--no-acl` mencegah error akibat perbedaan nama role/ownership antar server; atur privilege `<app_db_user>` secara eksplisit setelah restore selesai jika diperlukan.
   - `--exit-on-error` menghentikan restore segera bila ada error schema, constraint, atau extension dependency.

---

## 8. Restore Validation Checklist (Strictly Read-Only)

Setelah restore ke `<restore_db_name>` selesai, lakukan validasi tanpa mengubah data:

### A. Database Integrity
- [ ] Koneksi ke `<restore_db_name>` berhasil.
- [ ] Seluruh 16 tabel domain (`users`, `games`, `platforms`, `genres`, `tags`, `game_platform`, `game_genre`, `game_tag`, `products`, `product_provider_mappings`, `orders`, `payments`, `top_up_transactions`, `payment_webhook_logs`, `top_up_callback_logs`, `admin_audit_logs`) serta tabel infrastruktur (`personal_access_tokens`, `jobs`, `failed_jobs`, `migrations`, dll.) tersedia pada schema `public`.
- [ ] Foreign keys, unique constraints (`top_up_transactions_order_id_unique`, `top_up_transactions_idempotency_key_unique`, `product_provider_mappings_product_provider_unique`, `users_email_lower_trim_unique`), partial unique index (`payments_one_active_per_order_unique`), dan index sorting Phase 8.5 tersedia.
- [ ] Nilai sequence (`pg_sequences` / `last_value`) konsisten dengan `MAX(id)` tabel terkait.
- [ ] Extension `plpgsql` tersedia.

### B. Application Compatibility (Read-Only Environment Terpisah)
- [ ] Menggunakan environment uji terisolasi yang menunjuk ke `<restore_db_name>`, `php artisan migrate:status` berjalan tanpa error.
- [ ] Pembacaan model read-only berhasil tanpa memicu `INSERT`/`UPDATE`.

### C. TopUp Game Data Integrity (Read-Only `SELECT`)
- [ ] Hitung jumlah baris pada `orders`, `payments`, `top_up_transactions`, `users`, `products`, `product_provider_mappings`, `admin_audit_logs`, `payment_webhook_logs`, dan `top_up_callback_logs` serta bandingkan kewajarannya terhadap baseline sebelum insiden.
- [ ] Pastikan relasi `orders → payments`, `orders → top_up_transactions`, `products → product_provider_mappings`, `users → admin_audit_logs`, serta pivot taxonomy (`game_platform`, `game_genre`, `game_tag`) tidak memiliki orphan foreign key.
- [ ] Jangan memproses ulang webhook, callback, payment, atau top-up pada database hasil restore verifikasi.

---

## 9. Recovery Procedure & RPO/RTO Targets

### Target Awal yang Direkomendasikan (Belum Dijamin)
- **Target RPO (Recovery Point Objective):** `≤ 24 jam` untuk daily logical backup (dapat diperketat bila Point-in-Time Recovery / WAL archiving ditambahkan di masa depan).
- **Target RTO (Recovery Time Objective):** `≤ 1–2 jam` termasuk restore, validasi integritas, dan cutover.
- *Target di atas adalah baseline perencanaan dan harus disepakati ulang berdasarkan kapasitas database, ukuran dump, dan SLA deployment.*

### Alur Penanganan Insiden
1. **Incident Assessment:** Hentikan traffic tulis / aktifkan mode maintenance (`php artisan down`) serta hentikan queue worker agar tidak terjadi split-brain data.
2. **Pemilihan Backup:** Pilih arsip terbaru yang lulus verifikasi SHA-256 dan `pg_restore --list`.
3. **Isolated Restore & Validation:** Restore ke `<restore_db_name>` baru dan jalankan seluruh checklist Bagian 8.
4. **Approval Sebelum Cutover:** Pastikan pemilik sistem menyetujui cutover setelah membandingkan gap transaksi pasca-backup terakhir.
5. **Rollback Jika Gagal:** Pertahankan snapshot database lama tetap utuh hingga cutover terverifikasi stabil; jika gagal, arahkan kembali koneksi ke snapshot/instance sebelumnya.

### Skenario Kegagalan Spesifik
- **File backup korup:** Jatuh kembali ke backup valid sebelumnya (`n-1`) dan catat rentang waktu kehilangan data.
- **Storage penuh:** Bebaskan disk log lama/temp terlebih dahulu atau restore ke volume/host baru yang memiliki minimal `3×` ukuran dump terkompresi.
- **Versi PostgreSQL tidak kompatibel:** Gunakan binary `pg_restore` dengan versi ≥ versi server tujuan.
- **Extension dependency hilang:** Pastikan `plpgsql` tersedia dan superuser/managed DB role mengizinkan registrasi extension sebelum menjalankan `pg_restore`.

---

## 10. Security Considerations

- **Repository hygiene:** Dilarang menyimpan `.sql`, `.dump`, `.bak`, atau `.env` di dalam repository Git.
- **Credential handling:** Jangan menaruh password database di CLI flags, cron inline, atau log CI. Gunakan `.pgpass` dengan izin ketat (`0600`).
- **Encryption & Transfer:** Enkripsi arsip backup at-rest (mis. KMS / GPG / encrypted volume) dan transfer hanya melalui kanal terenkripsi (TLS/SFTP/SSH).
- **Retention deletion:** Penghapusan backup kedaluwarsa harus terisolasi dari direktori aplikasi aktif agar tidak menyentuh data operasional.

---

## 11. Operational Checklist

- [ ] `.pgpass` / credential store aman telah dikonfigurasi untuk `<deploy_user>`.
- [ ] `<backup_directory>` berada di luar repo dan memiliki monitoring kapasitas disk.
- [ ] Format dump `-Fc` dan verifikasi `sha256sum` + `pg_restore --list` dicatat.
- [ ] Uji restore terisolasi ke `<restore_db_name>` telah dilakukan dan checklist Bagian 8 lulus.

---

## 12. Limitations and Outstanding Requirements

- Backup, retensi, dan alerting **belum diotomasi** pada fase ini (dokumentasi prosedur saja; `automated backup` belum aktif).
- **PostgreSQL restore drill belum dijalankan/diverifikasi** pada environment PostgreSQL terpisah.
- Status kesiapan portfolio proyek tetap **`READY FOR PORTFOLIO DEMONSTRATION WITH LIMITATIONS`** (lihat [DEMO_RUNBOOK.md](DEMO_RUNBOOK.md) dan [erd.md](erd.md)).
- Logical backup (`pg_dump`) tidak menggantikan Point-in-Time Recovery (WAL archiving) apabila di masa depan dibutuhkan RPO mendekati nol.
