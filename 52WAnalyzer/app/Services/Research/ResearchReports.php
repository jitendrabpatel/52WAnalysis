<?php

namespace App\Services\Research;

use App\Models\Stock;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Saves generated research reports and shows each user the version they may see: admin-only parts
 * (rating, target price, entry range, position size) are removed for everyone else, on the server,
 * so they never reach the page or the Word download.
 */
class ResearchReports
{
    /** A report older than this is offered for regeneration. */
    public const FRESH_FOR_DAYS = 7;

    public function __construct(private readonly ResearchReportBuilder $builder) {}

    /**
     * @return array{payload: array<string, mixed>, created_at: string}|null
     */
    public function latest(Stock $stock): ?array
    {
        $row = DB::table('research_reports')->where('stock_id', $stock->id)->orderByDesc('id')->first(['payload', 'created_at']);

        return $row === null ? null : ['payload' => json_decode($row->payload, true), 'created_at' => (string) $row->created_at];
    }

    /**
     * @return array<string, mixed>
     */
    public function generate(Stock $stock, ?User $user, bool $refreshData = false): array
    {
        $payload = $this->builder->build($stock, $refreshData);
        DB::table('research_reports')->insert([
            'stock_id' => $stock->id,
            'user_id' => $user?->id,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Keep the five most recent reports per stock.
        $keep = DB::table('research_reports')->where('stock_id', $stock->id)->orderByDesc('id')->limit(5)->pluck('id');
        DB::table('research_reports')->where('stock_id', $stock->id)->whereNotIn('id', $keep)->delete();

        return $payload;
    }

    /**
     * The report as this user may see it.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function visibleTo(array $payload, ?User $user): array
    {
        if ($user?->isAdmin()) {
            return $payload + ['shows_admin' => true];
        }

        foreach ($payload['sections'] as &$section) {
            $section['blocks'] = array_values(array_filter($section['blocks'], fn (array $block): bool => ! ($block['admin'] ?? false)));
        }
        unset($section);
        foreach (['rating', 'target', 'upside_pct'] as $key) {
            $payload['cover'][$key] = null;
        }

        return $payload + ['shows_admin' => false];
    }
}
