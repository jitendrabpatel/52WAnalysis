<?php

namespace App\Models;

use Database\Factories\CreditTransactionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreditTransaction extends Model
{
    /** @use HasFactory<CreditTransactionFactory> */
    use HasFactory;

    public const TYPE_MONTHLY_GRANT = 'monthly_grant';

    public const TYPE_TRIAL_GRANT = 'trial_grant';

    public const TYPE_PURCHASE = 'purchase';

    public const TYPE_ADMIN_GRANT = 'admin_grant';

    public const TYPE_SPEND = 'spend';

    public const TYPE_REFUND = 'refund';

    protected $fillable = [
        'user_id',
        'type',
        'amount',
        'balance_after',
        'reference',
        'description',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'balance_after' => 'integer',
            'meta' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
