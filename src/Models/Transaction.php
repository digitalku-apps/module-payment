<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One payment attempt for a payable (type + payable_id) at the provider.
 *
 * @property int $id
 * @property string $order_id
 * @property string $type
 * @property string $payable_id
 * @property int $amount
 * @property string $currency
 * @property string $status
 * @property string|null $fraud_status
 * @property string|null $payment_type
 * @property string $provider
 * @property string|null $provider_transaction_id
 * @property string|null $snap_token
 * @property string|null $redirect_url
 * @property string|null $return_url
 * @property string|null $description
 * @property array<string, mixed>|null $customer
 * @property list<array<string, mixed>>|null $items
 * @property array<string, mixed>|null $notification
 * @property string|null $note
 * @property int|null $user_id
 * @property Carbon|null $paid_at
 * @property Carbon|null $fulfilled_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $checked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Transaction extends Model
{
    public const string PENDING = 'pending';

    public const string CAPTURE = 'capture';

    public const string SETTLEMENT = 'settlement';

    public const string DENY = 'deny';

    public const string CANCEL = 'cancel';

    public const string EXPIRE = 'expire';

    public const string FAILURE = 'failure';

    public const string REFUND = 'refund';

    public const string PARTIAL_REFUND = 'partial_refund';

    public const array STATUSES = [
        self::PENDING, self::CAPTURE, self::SETTLEMENT, self::DENY, self::CANCEL,
        self::EXPIRE, self::FAILURE, self::REFUND, self::PARTIAL_REFUND,
    ];

    /** Final states without money received. */
    public const array FAILED = [self::DENY, self::CANCEL, self::EXPIRE, self::FAILURE];

    public const array REFUNDED = [self::REFUND, self::PARTIAL_REFUND];

    protected $table = 'dk_payment_transactions';

    protected $guarded = ['id'];

    protected $hidden = ['snap_token'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'customer' => 'array',
            'items' => 'array',
            'notification' => 'array',
            'paid_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'expires_at' => 'datetime',
            'checked_at' => 'datetime',
        ];
    }

    /** @return HasMany<TransactionEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(TransactionEvent::class, 'transaction_id');
    }

    /** Money received: settlement, or a card capture the fraud check accepted. */
    public static function paidStatus(string $status, ?string $fraud): bool
    {
        return $status === self::SETTLEMENT || ($status === self::CAPTURE && in_array($fraud, [null, '', 'accept'], true));
    }

    public function isPaid(): bool
    {
        return self::paidStatus($this->status, $this->fraud_status);
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING || ($this->status === self::CAPTURE && ! $this->isPaid());
    }

    public function isFailed(): bool
    {
        return in_array($this->status, self::FAILED, true);
    }

    public function isRefunded(): bool
    {
        return in_array($this->status, self::REFUNDED, true);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Badge variant for the admin UI. */
    public function statusVariant(): string
    {
        return match (true) {
            $this->isPaid() => 'success',
            $this->isPending() => 'warning',
            $this->isRefunded() => 'info',
            default => 'danger',
        };
    }
}
