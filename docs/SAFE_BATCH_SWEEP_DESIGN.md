# Safe Batch Reconciliation & Recovery — Technical Design Specification

> **Status:** **DESIGN SPECIFICATION ONLY (Belum Diimplementasikan).**
> Dokumen ini merancang spesifikasi teknis untuk command batch-sweep masa mendatang tanpa mengubah `payments:reconcile` maupun `topups:recover` yang sudah ada.

---

## 1. Latar Belakang
Command `payments:reconcile` dan `topups:recover` saat ini sengaja dirancang untuk **satu record spesifik** guna mencegah eksekusi massal yang tidak terkendali. Untuk otomatisasi di masa mendatang, diperlukan command terpisah (mis. `payments:reconcile-stale` dan `topups:recover-stale`) dengan pembatasan ketat.

---

## 2. Candidate Selection (Seleksi Kandidat Konservatif)

- **Batas usia stale (configurable):**
  - Contoh default konservatif: hanya record dengan `updated_at <= now()->subMinutes(10)` (payment) atau `paid_at <= now()->subMinutes(5)` (top-up yang tertahan).
- **Explicit batch limit:**
  - Wajib memiliki opsi `--limit=` dengan default konservatif (mis. `20`) dan batas keras maksimum (mis. `50`) per eksekusi.
  - Wajib `orderBy('id')` deterministik sehingga tidak pernah memproses seluruh tabel tanpa batas.
- **Jangan** memilih record historis di luar kriteria stale atau yang sudah final (`success`, `expired`, `failed`, `refunded`, `cancelled`).

---

## 3. Payment Reconciliation Batch Rules

- **Status eligible:** Hanya payment berstatus `pending` atau `challenged` yang telah melewati batas usia stale.
- **Monotonicity:** Tidak boleh menurunkan status `PAID` menjadi status lebih rendah.
- **Verifikasi Midtrans:** Memanggil `PaymentReconciliationService::reconcile($paymentId)` per record secara terisolasi, menghormati timeout HTTP SDK (`MidtransSnapClient`) dan menangkap gateway/network error tanpa menghentikan batch.
- **Idempotency & Integrity:** Tidak pernah membuat record `Payment` baru dari proses reconciliation dan tetap menghormati deteksi `late_settlement_requires_review` apabila order sudah `expired`/`failed`.

---

## 4. Top-Up Recovery Batch Rules

- **Eligibility ketat:** Hanya order dengan payment `PAID` yang tidak memiliki `TopUpTransaction` sukses, tidak sedang `in_flight`/`reconciling`, tidak berstatus `refunded`, dan tidak ditandai `reconciliation_required = true`.
- **Global Lock Ordering:** Wajib mempertahankan urutan kunci database:
  `Order → Payment → TopUpTransaction` (`lockForUpdate()`).
- **Retry & Idempotency:** Hormati batas `attempt_count` maksimum, pertahankan `idempotency_key` yang sama untuk retry yang eligible, dan jangan pernah mengulang fulfillment yang sudah `success`.

---

## 5. Operational Safety Controls

- **Dry-Run Mode (`--dry-run`):** Menampilkan kandidat ID dan jumlah record yang akan diproses tanpa memanggil gateway atau mengubah database.
- **Per-Record Error Isolation:** Kegagalan pada satu record dicatat ke log terstruktur (tanpa secret/payload mentah) lalu batch melanjutkan ke record berikutnya.
- **Concurrency & Overlap Control:** Gunakan `withoutOverlapping()` pada scheduler serta `lockForUpdate()` di level database transaksi.
- **Safe Interruption:** Setiap record diproses dalam transaksi terpisah sehingga penghentian proses di tengah batch tidak meninggalkan state parsial.

---

## 6. Scheduling Policy (Syarat Sebelum Diaktifkan)

Batch command **dilarang** didaftarkan ke `routes/console.php` sebelum seluruh syarat berikut terpenuhi:
1. Command terpisah (`*-stale`) telah diimplementasikan tanpa merusak `payments:reconcile` / `topups:recover`.
2. Automated Pest tests tersedia untuk SQLite dan PostgreSQL (mencakup `--dry-run`, `--limit`, stale threshold, lock safety, dan error isolation).
3. Idempotency dan concurrency terbukti aman pada pengujian.
4. Monitoring log dan alert untuk job gagal / `reconciliation_required` tersedia di environment target.
