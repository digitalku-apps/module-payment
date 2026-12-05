<?php

namespace Digitalku\Modules\Payment\Tests\Fixtures;

use Digitalku\Modules\Payment\Contracts\HandlesFailedPayments;
use Digitalku\Modules\Payment\Contracts\HandlesRefunds;
use Digitalku\Modules\Payment\Contracts\PayableResolver;
use Digitalku\Modules\Payment\Models\Transaction;
use Digitalku\Modules\Payment\Payable;
use Digitalku\Modules\Payment\PayableItem;
use Illuminate\Contracts\Auth\Authenticatable;
use RuntimeException;

/** Bills: id => amount; "refuse" is refused; the item lines are split 2:1 when the amount allows. */
class FakePayable implements HandlesFailedPayments, HandlesRefunds, PayableResolver
{
    /** @var array<string, int> */
    public static array $bills = [];

    /** @var list<string> */
    public static array $paid = [];

    /** @var list<string> */
    public static array $failed = [];

    /** @var list<string> */
    public static array $refunded = [];

    public static bool $throwOnPaid = false;

    /** @var array<string, \DateTimeInterface> */
    public static array $deadlines = [];

    public static function reset(): void
    {
        self::$bills = ['A1' => 150000, 'B2' => 100000];
        self::$paid = self::$failed = self::$refunded = [];
        self::$throwOnPaid = false;
        self::$deadlines = [];
    }

    public function resolve(string $payableId, ?Authenticatable $user): ?Payable
    {
        $amount = self::$bills[$payableId] ?? null;
        if ($amount === null) {
            return null;
        }

        return new Payable(
            amount: $amount,
            description: 'Tagihan '.$payableId,
            returnUrl: 'http://localhost/tagihan/'.$payableId,
            customerName: 'Budi Mahasiswa',
            customerEmail: 'budi@kampus.test',
            customerPhone: '08123456789',
            items: $amount % 3 === 0 ? [
                new PayableItem('SPP '.$payableId, $amount / 3, 2, 'spp'),
                new PayableItem('Praktikum', $amount / 3),
            ] : [],
            expiresAt: self::$deadlines[$payableId] ?? null,
        );
    }

    public function paid(string $payableId, Transaction $transaction): void
    {
        if (self::$throwOnPaid) {
            throw new RuntimeException('app is down');
        }
        self::$paid[] = $payableId;
    }

    public function failed(string $payableId, Transaction $transaction): void
    {
        self::$failed[] = $payableId.':'.$transaction->status;
    }

    public function refunded(string $payableId, Transaction $transaction): void
    {
        self::$refunded[] = $payableId;
    }
}
