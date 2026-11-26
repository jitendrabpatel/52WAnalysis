<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockEvent extends Model
{
    public const SOURCE_BULK_DEAL = 'bulk_deal';

    public const SOURCE_BLOCK_DEAL = 'block_deal';

    public const SOURCE_NEWS = 'news';

    public const SOURCE_SECTOR_NEWS = 'sector_news';

    public const SOURCE_ANNOUNCEMENT = 'announcement';

    /**
     * Categories a headline can be filed under.
     *
     * @var list<string>
     */
    public const CATEGORIES = [
        'results', 'order', 'buyback', 'dividend', 'fundraise', 'management', 'regulatory',
        'deal', 'rating', 'expansion', 'shareholding', 'board_meeting', 'general',
    ];

    protected $fillable = [
        'stock_id',
        'sector',
        'source',
        'category',
        'headline',
        'detail',
        'url',
        'publisher',
        'event_date',
        'published_at',
        'sentiment',
        'importance',
        'sentiment_reason',
        'classified_by',
        'meta',
        'external_id',
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'published_at' => 'datetime',
            'sentiment' => 'integer',
            'importance' => 'integer',
            'meta' => 'array',
        ];
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }

    public function isNews(): bool
    {
        return in_array($this->source, [self::SOURCE_NEWS, self::SOURCE_SECTOR_NEWS, self::SOURCE_ANNOUNCEMENT], true);
    }

    public function isDeal(): bool
    {
        return in_array($this->source, [self::SOURCE_BULK_DEAL, self::SOURCE_BLOCK_DEAL], true);
    }
}
