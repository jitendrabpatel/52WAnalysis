<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MutualFundHolding extends Model
{
    protected $fillable = [
        'scheme_code',
        'scheme_name',
        'category',
        'amc',
        'fincode',
        'stock_id',
        'stock_key',
        'stock_name',
        'month_label',
        'holding_month',
        'shares',
        'weight_pct',
        'value_cr',
    ];

    protected function casts(): array
    {
        return [
            'holding_month' => 'date',
            'shares' => 'integer',
            'weight_pct' => 'decimal:4',
            'value_cr' => 'decimal:2',
        ];
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }
}
