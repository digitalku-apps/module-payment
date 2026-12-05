# Module Payment

Pembayaran online untuk aplikasi Digitalku (tagihan Siakad kampus/sekolah, nanti e-commerce).
Penyedia pertama: **Midtrans Snap** (alur redirect, tanpa popup JS), lewat HTTP client Laravel (tanpa SDK).

> Diuji dengan respons Midtrans tiruan (`Http::fake`). Coba di **sandbox** sebelum mode production.

## Fitur

- **Pengaturan → Pembayaran → Midtrans** (`payment.settings.update`): aktif/nonaktif (bawaan nonaktif),
  mode sandbox/production, merchant ID, client key, **server key (disimpan terenkripsi)**, batas waktu bayar
  (jam, bawaan 24), metode yang diizinkan (`enabled_payments`, dipisah koma). Card menampilkan
  **URL notifikasi** untuk ditempel di dashboard Midtrans.
- **Transaksi pembayaran** (`payment.transactions.view`): tabel dengan pencarian Order ID, saringan status,
  jenis dan tanggal; drawer detail dengan riwayat status, notifikasi terakhir (apa adanya), dan **Cek ulang status**.
- Notifikasi Midtrans (`POST /payment/midtrans/notification`): tanpa sesi/CSRF/login, dibatasi laju.
  Tanda tangan `sha512(order_id + status_code + gross_amount + server_key)` diperiksa dengan `hash_equals`
  (salah → 403). Isi notifikasi **tidak dipercaya**: status selalu diambil dari status API
  (`GET /v2/{order_id}/status`), jumlah dan mata uang dicocokkan dengan transaksi tersimpan.
  Order tidak dikenal → 200; status API gagal → 503 (Midtrans mengulang).
- Kembali dari Midtrans (`GET /payment/return?order_id=…`): status dicek langsung lalu diarahkan ke
  URL kembali milik aplikasi (hanya URL yang tersimpan; tidak ada open redirect). Flash: `dk.toast`,
  `payment.status`, `payment.order_id`.
- `php artisan dk:payment:check-pending` (alias `payment:check-pending`), terjadwal tiap 10 menit saat aktif:
  cek ulang transaksi menunggu, tandai kedaluwarsa, dan ulangi callback `paid()` yang sempat gagal.
- Server key tidak pernah ditulis ke log atau pesan galat; galat API menjadi `PaymentException` dengan
  pesan aman (kode HTTP + teks galat Midtrans) dan di-`report()`.

Status: `pending`, `capture`, `settlement`, `deny`, `cancel`, `expire`, `failure`, `refund`, `partial_refund`.
**Lunas** = `settlement`, atau `capture` dengan `fraud_status` `accept`. Status lunas tidak bisa mundur
(kecuali ke refund).

## Kontrak untuk aplikasi

### 1. Resolver per jenis tagihan

```php
use Digitalku\Modules\Payment\Contracts\PayableResolver;
use Digitalku\Modules\Payment\Contracts\HandlesFailedPayments; // opsional
use Digitalku\Modules\Payment\Models\Transaction;
use Digitalku\Modules\Payment\Payable;
use Digitalku\Modules\Payment\PayableItem;
use Illuminate\Contracts\Auth\Authenticatable;

class TagihanPayable implements PayableResolver, HandlesFailedPayments
{
    /** Null = tolak (tidak ada, bukan milik user, sudah lunas, ...). Otorisasi tugas aplikasi. */
    public function resolve(string $payableId, ?Authenticatable $user): ?Payable
    {
        $tagihan = Tagihan::query()->whereKey($payableId)->where('mahasiswa_id', $user?->mahasiswa?->id)->first();
        if (! $tagihan || $tagihan->lunas()) {
            return null;
        }

        return new Payable(
            amount: $tagihan->sisa(),                 // rupiah utuh (int)
            description: 'Tagihan '.$tagihan->nama,
            returnUrl: route('siakad.tagihan.show', $tagihan),
            customerName: $user->name,
            customerEmail: $user->email,
            customerPhone: $tagihan->mahasiswa->hp,
            items: [new PayableItem('SPP', $tagihan->sisa())], // opsional; total harus = amount
            expiresAt: $tagihan->jatuh_tempo,                           // opsional; batas bayar, setting jadi bawaan
        );
    }

    /** Sekali per transaksi, di dalam DB transaction (lempar exception → rollback, diulang nanti). */
    public function paid(string $payableId, Transaction $transaction): void
    {
        Tagihan::findOrFail($payableId)->catatPembayaran($transaction->amount, 'midtrans', $transaction->order_id);
    }

    public function failed(string $payableId, Transaction $transaction): void {} // deny/cancel/expire/failure
}
```

Opsional juga: `HandlesRefunds::refunded(string $payableId, Transaction $transaction)`.
Event `Digitalku\Modules\Payment\Events\PaymentSettled` (dikirim sekali, setelah commit) bisa didengarkan sebagai ganti/selain `paid()`.

### 2. Daftarkan di service provider aplikasi

```php
use Digitalku\Modules\Payment\PaymentRegistry;

$this->callAfterResolving(PaymentRegistry::class, fn (PaymentRegistry $r) =>
    $r->payable('siakad.tagihan', TagihanPayable::class, 'siakad::keuangan.tagihan'));
```

`callAfterResolving` aman bila modul payment tidak terpasang atau nonaktif.

### 3. Tombol "Bayar online"

```blade
<x-payment::pay-button type="siakad.tagihan" :id="$tagihan->id" />
<x-payment::pay-button type="pmb.formulir" :id="$daftar->id" label="Bayar sekarang" button-class="btn btn-primary" />
```

Tidak menampilkan apa pun bila pembayaran online nonaktif (`Payment::enabled()`). Form POST ke
`dk.payment.start` → `Payment::start()` → redirect ke halaman pembayaran Midtrans. Ditolak resolver → 403.

### 4. API

```php
$payment = app(\Digitalku\Modules\Payment\Payment::class);
$payment->enabled();                                    // bool
$trx = $payment->start('siakad.tagihan', '12', $user);  // Transaction (memakai ulang transaksi menunggu yang masih berlaku)
$payment->check($trx);                                  // tanya status ke Midtrans dan terapkan
$payment->latest('siakad.tagihan', '12');               // transaksi terakhir sebuah tagihan
```

## Route

| Nama | Metode & URL | Middleware |
|---|---|---|
| `dk.payment.start` | `POST /payment/start` (`type`, `id`) | web, throttle 20/menit |
| `dk.payment.return` | `GET /payment/return` | web, throttle 30/menit |
| `dk.payment.midtrans.notification` | `POST /payment/midtrans/notification` | throttle saja |
| `dk.payment.admin.index` | `GET /admin/payment` | admin + `payment.transactions.view` |

## Tabel

- `dk_payment_transactions`: satu percobaan bayar per tagihan (`order_id` `DK-<ulid>`, jenis, id tagihan, jumlah,
  status, token Snap, URL redirect, notifikasi terakhir, `paid_at`, `fulfilled_at`, `expires_at`).
- `dk_payment_events`: riwayat status (dibuat, notifikasi, kembali, cek, terjadwal, manual) beserta data mentah.

## Pengembangan

```bash
composer install
vendor/bin/pest
vendor/bin/phpstan analyse
vendor/bin/pint --test
```

Lisensi: AGPL-3.0-only (lihat `LICENSE`).
