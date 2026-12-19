# TopUp Game — Queue Worker Operations & Recovery Runbook

Dokumen ini menjelaskan konfigurasi operasional **Laravel Queue Worker** untuk deployment **TopUp Game** berdasarkan implementasi aktual pada `config/queue.php`, `app/Jobs/ProcessTopUp.php`, dan `app/Notifications/VerifyEmailQueuedNotification.php`.

> **Catatan Environment:** Nilai `<app_path>`, `<deploy_user>`, dan `<php_binary>` adalah placeholder. Sesuaikan dengan server target. Jangan pernah menjalankan **Supervisor** dan **systemd** secara bersamaan untuk worker yang sama.

---

## 1. Konfigurasi Queue Aktual

| Komponen | Nilai / Perilaku Aktual | Sumber |
|---|---|---|
| Default connection | `QUEUE_CONNECTION=database` | `config/queue.php` |
| Queue table | `jobs` (`DB_QUEUE_TABLE=jobs`) | `config/queue.php` |
| `retry_after` | `90` detik (`DB_QUEUE_RETRY_AFTER=90`) | `config/queue.php` |
| Failed jobs storage | `database-uuids` pada tabel `failed_jobs` | `config/queue.php` |
| Job utama | `App\Jobs\ProcessTopUp` (`ShouldQueue`, `ShouldBeUnique`) | `app/Jobs/ProcessTopUp.php` |
| `ProcessTopUp::$tries` | `3` | `app/Jobs/ProcessTopUp.php` |
| `ProcessTopUp::$timeout` | `60` detik | `app/Jobs/ProcessTopUp.php` |
| `ProcessTopUp::$uniqueFor` | `300` detik (`uniqueId() = (string) $order->id`) | `app/Jobs/ProcessTopUp.php` |
| `ProcessTopUp::$backoff` | `[10, 30, 60]` detik | `app/Jobs/ProcessTopUp.php` |
| Dispatch timing fulfillment | `ProcessTopUp::dispatch($order)->afterCommit()` | `PaymentWebhookService`, `PaymentReconciliationService`, `TopUpRecoveryService` |
| Notifikasi email verifikasi | `App\Notifications\VerifyEmailQueuedNotification` (`ShouldQueue`, `ShouldQueueAfterCommit`) | `app/Notifications/VerifyEmailQueuedNotification.php` |
| Email verification tries/timeout/backoff | `$tries = 3`, `$timeout = 30` detik, `$backoff = [10, 30, 60]` | `RegisterController`, `EmailVerificationController`, `ProfileController` |

### Aturan Kritis `retry_after` vs `--timeout`
- `DB_QUEUE_RETRY_AFTER` (`90` detik) **harus lebih besar** daripada timeout job/notifikasi terlama (`ProcessTopUp::$timeout = 60` detik, `VerifyEmailQueuedNotification::$timeout = 30` detik) agar job yang masih berjalan tidak dilepas ulang ke worker lain sebelum selesai atau timeout.
- `stopwaitsecs` (Supervisor) dan `TimeoutStopSec` (systemd) ditetapkan ke **`75` detik** (`> 60` detik timeout job) agar worker sempat menyelesaikan job aktif saat graceful shutdown/restart.

---

## 2. Perintah Worker Produksi yang Direkomendasikan

```bash
<php_binary> <app_path>/artisan queue:work database \
  --sleep=3 \
  --tries=3 \
  --timeout=60 \
  --max-time=3600 \
  --max-jobs=1000
```

Penjelasan flag:
- `--sleep=3`: jeda 3 detik saat antrean kosong agar tidak membebani PostgreSQL dengan polling berlebih.
- `--tries=3`: konsisten dengan `ProcessTopUp::$tries = 3`.
- `--timeout=60`: konsisten dengan `ProcessTopUp::$timeout = 60`.
- `--max-time=3600` & `--max-jobs=1000`: memicu recycle worker secara berkala (dikelola ulang otomatis oleh Supervisor/systemd) untuk mencegah kebocoran memori jangka panjang.

---

## 3. Memilih Supervisor vs systemd

Gunakan **salah satu** saja untuk menjalankan worker:

| Kriteria | Supervisor (`docs/deployment/supervisor/topup-game-worker.conf.example`) | systemd (`docs/deployment/systemd/topup-game-worker.service.example`) |
|---|---|---|
| Cocok untuk | Manajemen multi-worker (`numprocs`), log file per program yang terpisah | Server Linux minimal tanpa paket tambahan (`systemd` bawaan OS) |
| Reload & restart | `supervisorctl reread && supervisorctl update` | `systemctl daemon-reload && systemctl restart topup-game-worker` |

### Perintah Operasional Supervisor
```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status topup-game-worker:*
sudo supervisorctl restart topup-game-worker:*
```

### Perintah Operasional systemd
```bash
sudo systemctl daemon-reload
sudo systemctl enable --now topup-game-worker
sudo systemctl status topup-game-worker
sudo systemctl restart topup-game-worker
```

### Graceful Restart Setelah Deployment
Setiap deploy kode baru, jalankan:
```bash
cd <app_path>
<php_binary> artisan queue:restart
```
Worker akan menyelesaikan job yang sedang berjalan lalu keluar dengan aman dan dijalankan ulang oleh Supervisor/systemd.

---

## 4. Queue Monitoring & Failure Recovery

### A. Memeriksa Antrean & Failed Jobs
```bash
cd <app_path>
<php_binary> artisan queue:monitor database:default --max=50
<php_binary> artisan queue:failed
```
- Jangan mencetak seluruh payload mentah ke log publik atau laporan apabila berisi metadata sensitif.
- Periksa log aplikasi pada `storage/logs/` untuk melihat pesan error `ProcessTopUp::failed()` (`order_id`, `order_number`, error summary).

### B. Retry Selective Failed Job (Hindari Retry Massal Buta)
1. Verifikasi status order/payment/top-up terlebih dahulu melalui Admin Panel (`/admin/orders`, `/admin/top-ups`) atau query read-only.
2. Untuk order `PAID` yang gagal atau terhenti karena worker mati, prioritaskan command recovery yang idempotent:
   ```bash
   <php_binary> artisan topups:recover --order=<order_number>
   ```
3. Atau retry satu UUID spesifik jika aman:
   ```bash
   <php_binary> artisan queue:retry <failed_job_uuid>
   ```
4. **Dilarang menjalankan `php artisan queue:retry all`** secara buta pada data aktif karena dapat mengulang job yang tidak lagi eligible atau sudah ditangani manual.

### C. Menangani Worker Berhenti atau Job Timeout
- Jika worker berhenti (`stopped`/`inactive`), periksa status Supervisor/systemd dan log error PHP/PostgreSQL, lalu jalankan ulang worker.
- `ProcessTopUp` menerapkan `ShouldBeUnique` (`uniqueFor = 300`) serta database locking (`Order → Payment → TopUpTransaction`) sehingga job yang dipicu ulang aman dari double fulfillment.
- Jika antrean terus bertambah (`jobs` count meningkat), periksa konektivitas database, kecepatan provider top-up, dan jumlah `numprocs` worker.
