<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One checkout for a plan period. Created when the gateway order is made (status CREATED) and marked
 * SUCCESS only after the gateway's signature (and the payment itself) has been verified. Amounts are
 * exact integer paise; `amount` keeps the rupee total for older reports.
 */
class Payment extends Model
{
    use HasFactory;

    public const STATUS_CREATED = 'CREATED';

    public const STATUS_SUCCESS = 'SUCCESS';

    public const STATUS_FAILED = 'FAILED';

    protected $fillable = [
        'user_id',
        'gateway',
        'gateway_order_id',
        'gateway_payment_id',
        'gateway_signature',
        'plan_tier',
        'billing_cycle',
        'amount',
        'base_paise',
        'gst_paise',
        'total_paise',
        'currency',
        'payment_method',
        'status',
        'invoice_number',
        'period_starts_at',
        'period_ends_at',
        'paid_at',
        'verified_via',
        'failure_reason',
        'gateway_response',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'base_paise' => 'integer',
        'gst_paise' => 'integer',
        'total_paise' => 'integer',
        'period_starts_at' => 'datetime',
        'period_ends_at' => 'datetime',
        'paid_at' => 'datetime',
        'gateway_response' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_SUCCESS;
    }

    /**
     * Rupees from paise, for display.
     */
    public static function rupees(int $paise): string
    {
        return '₹'.number_format($paise / 100, 2);
    }
}
