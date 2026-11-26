<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PortfolioAssetPrice extends Model
{
    protected $fillable = [
        'user_id',
        'asset_type',
        'instrument_key',
        'instrument_name',
        'price',
        'price_date',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:6',
            'price_date' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
