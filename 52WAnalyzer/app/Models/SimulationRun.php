<?php

namespace App\Models;

use Database\Factories\SimulationRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SimulationRun extends Model
{
    /** @use HasFactory<SimulationRunFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'params_hash',
        'parameters',
        'credits_spent',
        'signal_count',
        'result',
        'data_through',
    ];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'result' => 'array',
            'credits_spent' => 'integer',
            'signal_count' => 'integer',
            'data_through' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
