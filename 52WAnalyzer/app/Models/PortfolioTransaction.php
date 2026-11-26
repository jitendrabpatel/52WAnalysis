<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PortfolioTransaction extends Model
{
    protected $fillable = [
        'portfolio_id',
        'stock_id',
        'asset_type',
        'transaction_type',
        'instrument_key',
        'instrument_name',
        'symbol',
        'scheme_code',
        'transaction_date',
        'quantity',
        'unit_price',
        'amount',
        'fees',
        'external_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'transaction_date' => 'date',
            'quantity' => 'decimal:6',
            'unit_price' => 'decimal:6',
            'amount' => 'decimal:2',
            'fees' => 'decimal:2',
        ];
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(Portfolio::class);
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }
}
