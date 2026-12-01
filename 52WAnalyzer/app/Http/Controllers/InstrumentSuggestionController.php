<?php

namespace App\Http\Controllers;

use App\Models\Stock;
use App\Services\SiteSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InstrumentSuggestionController extends Controller
{
    public function index(Request $request, SiteSearch $siteSearch): JsonResponse
    {
        $validated = $request->validate([
            'term' => ['required', 'string', 'min:2', 'max:100'],
            'type' => ['sometimes', 'string', Rule::in(['stock', 'fund', 'sector', 'all'])],
        ]);
        $term = trim(str_replace(['%', '_'], '', $validated['term']));
        $normalizedTerm = mb_strtolower($term);
        $type = $validated['type'] ?? 'all';
        $suggestions = collect();

        if ($term !== '' && in_array($type, ['stock', 'all'], true)) {
            $stocks = Stock::query()
                ->with('marketIndices:id,name')
                ->where(function (Builder $query) use ($normalizedTerm): void {
                    $query->whereRaw('LOWER(symbol) LIKE ?', [$normalizedTerm.'%'])
                        ->orWhereRaw('LOWER(company_name) LIKE ?', ['%'.$normalizedTerm.'%']);
                })
                ->orderByRaw('CASE WHEN LOWER(symbol) LIKE ? THEN 0 ELSE 1 END', [$normalizedTerm.'%'])
                ->orderBy('symbol')
                ->limit(8)
                ->get(['id', 'symbol', 'company_name', 'series', 'asset_class']);

            foreach ($stocks as $stock) {
                $indices = $stock->marketIndices->pluck('name')->sort()->values();
                $details = collect([
                    $stock->marketCategoryLabel(),
                    $indices->take(4)->implode(', '),
                    $indices->count() > 4 ? '+'.($indices->count() - 4).' more indices' : null,
                ])->filter()->implode(' · ');

                $suggestions->push([
                    'type' => 'stock',
                    'value' => $stock->symbol,
                    'label' => $stock->company_name ?: $stock->symbol,
                    'detail' => $details,
                    'url' => route('search', ['q' => $stock->symbol]),
                ]);
            }
        }

        if ($term !== '' && in_array($type, ['fund', 'all'], true)) {
            $schemes = DB::table('mutual_fund_holdings')
                ->select('scheme_code', 'scheme_name', 'amc', 'category')
                ->whereRaw('LOWER(scheme_name) LIKE ?', ['%'.$normalizedTerm.'%'])
                ->distinct()
                ->orderByRaw('CASE WHEN LOWER(scheme_name) LIKE ? THEN 0 ELSE 1 END', [$normalizedTerm.'%'])
                ->orderBy('scheme_name')
                ->limit(8)
                ->get();

            foreach ($schemes as $scheme) {
                $suggestions->push([
                    'type' => 'fund',
                    'value' => $scheme->scheme_name,
                    'label' => $scheme->scheme_name,
                    'detail' => collect([
                        $scheme->amc,
                        $scheme->category,
                        $scheme->scheme_code ? 'Code '.$scheme->scheme_code : null,
                    ])->filter()->implode(' · '),
                    'url' => $scheme->scheme_code
                        ? route('mutual-funds.index', ['scheme_code' => $scheme->scheme_code])
                        : route('mutual-funds.index'),
                ]);
            }
        }

        if ($term !== '' && in_array($type, ['sector', 'all'], true)) {
            $sectors = Stock::query()
                ->whereNotNull('sector')
                ->where('sector', '!=', '')
                ->whereRaw('LOWER(sector) LIKE ?', ['%'.$normalizedTerm.'%'])
                ->select('sector')
                ->distinct()
                ->orderBy('sector')
                ->limit(6)
                ->get();

            foreach ($sectors as $sector) {
                $suggestions->push([
                    'type' => 'sector',
                    'value' => $sector->sector,
                    'label' => $sector->sector,
                    'detail' => 'Sector',
                    'url' => route('search', ['q' => $sector->sector]),
                ]);
            }
        }

        if ($term !== '' && $type === 'all') {
            foreach ($siteSearch->pages($term, $request->user()) as $page) {
                $suggestions->push([
                    'type' => 'page',
                    'value' => $page['locked'] ? ($page['tier'] ? $page['tier'].' plan' : 'Sign in') : '',
                    'label' => $page['label'],
                    'detail' => $page['detail'],
                    'url' => $page['url'],
                ]);
            }
        }

        return response()->json(['suggestions' => $suggestions->values()]);
    }
}
