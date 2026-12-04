<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Status history of a transaction: what was received or checked, and when.
 *
 * @property int $id
 * @property int $transaction_id
 * @property string $source
 * @property string|null $status
 * @property string|null $note
 * @property array<string, mixed>|null $payload
 * @property Carbon|null $created_at
 */
class TransactionEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'dk_payment_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
