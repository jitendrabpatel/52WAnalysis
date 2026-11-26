<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class MarketIndex extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'category',
        'constituent_url',
        'refreshed_at',
    ];

    protected function casts(): array
    {
        return [
            'refreshed_at' => 'datetime',
        ];
    }

    public function stocks(): BelongsToMany
    {
        return $this->belongsToMany(Stock::class, 'index_stock', 'market_index_id', 'stock_id');
    }
}
