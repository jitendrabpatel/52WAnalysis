<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockInsight extends Model
{
    protected $fillable = [
        'stock_id',
        'score',
        'label',
        'report',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'score' => 'float',
            'report' => 'array',
            'generated_at' => 'datetime',
        ];
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }
}
