# TopUp Game — Laravel Scheduler Operations

Dokumen ini menjelaskan cara menjalankan, memantau, dan memelihara **Laravel Scheduler** pada deployment **TopUp Game**.

---

## 1. Cron Entry Tunggal

Laravel Scheduler dijalankan melalui **satu** cron entry pada user deployment non-root (`crontab -u <deploy_user> -e`):

```cron
* * * * * cd <app_path> && <php_binary> artisan schedule:run >> /dev/null 2>&1
```

Ketentuan:
- Jalankan **hanya satu** cron `schedule:run` per aplikasi agar task tidak dieksekusi ganda.
- Pastikan `<php_binary>` menunjuk ke versi PHP CLI yang sama dengan aplikasi (`PHP 8.2+`, sesuai `composer.json`).
- Jangan menjalankan cron sebagai `root` jika aplikasi dan `storage/` dimiliki oleh `<deploy_user>`.

---

## 2. Status Jadwal Saat Ini (`routes/console.php`)

Periksa daftar jadwal aktif menggunakan:
```bash
cd <app_path>
<php_binary> artisan schedule:list
```

Saat ini `routes/console.php` mendaftarkan **satu task terjadwal aktif**:

| Command | Frekuensi | Concurrency Control | Sumber Konfigurasi |
|---|---|---|---|
| `orders:expire-unpaid` | `everyMinute()` (`* * * * *`) | `withoutOverlapping(10)` | `ExpireUnpaidOrdersCommand`, `config/orders.php` (`ORDER_EXPIRE_BATCH_SIZE=100`, `--batch-size=`) |

Sementara itu, dua command operasional lain tetap bersifat **single-record manual operator commands**:
- `payments:reconcile {--payment=} {--order=}` — wajib menerima ID payment atau `midtrans_order_id`; secara sengaja menolak eksekusi massal tanpa target.
- `topups:recover {--order=}` — wajib menerima `order_number`; secara sengaja menolak eksekusi massal tanpa target.

**Kebijakan Operasional:** Jangan menjadwalkan `payments:reconcile` atau `topups:recover` tanpa parameter pada `routes/console.php` karena eksekusi tanpa target akan selalu gagal (`exit code 1`). Spesifikasi batch automation lanjutan (`payments:reconcile-stale` & `topups:recover-stale`) tetap didokumentasikan secara terpisah pada [SAFE_BATCH_SWEEP_DESIGN.md](SAFE_BATCH_SWEEP_DESIGN.md) (*belum diimplementasikan*).

---

## 3. Monitoring & Troubleshooting Scheduler

1. **Verifikasi registrasi jadwal setelah deploy:**
   ```bash
   <php_binary> artisan schedule:list
   ```
2. **Uji eksekusi scheduler secara manual (read-only bila tidak ada task aktif):**
   ```bash
   <php_binary> artisan schedule:run
   ```
3. **Jika task masa depan gagal berjalan:**
   - Pastikan service `cron` / `crond` aktif di host.
   - Pastikan `<deploy_user>` memiliki izin tulis pada `<app_path>/storage/logs` dan cache store (`CACHE_STORE=database` untuk mutex `withoutOverlapping()`).
   - Pastikan jam sistem (`timedatectl`) tersinkronisasi NTP karena batas tanggal dan `withoutOverlapping()` bergantung pada clock server.
