<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BrokerConnection extends Model
{
    public const STATUS_CONNECTED = 'connected';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_ERROR = 'error';

    protected $fillable = [
        'user_id',
        'provider',
        'broker_user_id',
        'broker_user_name',
        'broker_email',
        'access_token',
        'token_expires_at',
        'status',
        'last_synced_at',
        'last_error',
        'portfolio_id',
        'consented_at',
    ];

    /**
     * The token must never leave the server, in JSON or otherwise.
     *
     * @var list<string>
     */
    protected $hidden = [
        'access_token',
    ];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'consented_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(Portfolio::class);
    }

    /**
     * A token past its expiry (brokers invalidate them every morning) cannot be used.
     */
    public function hasExpired(): bool
    {
        return $this->status === self::STATUS_EXPIRED
            || ($this->token_expires_at !== null && $this->token_expires_at->isPast());
    }
}
