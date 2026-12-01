<?php

namespace App\Http\Controllers;

use App\Models\Daily52wHigh;
use App\Models\DailyVolumeGainer;
use App\Models\DataArchive;
use App\Services\DailyAnalysisService;
use App\Services\DataArchiveService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class ArchiveController extends Controller
{
    /** @var array<int, string> */
    private const FILE_TYPES = ['52wh', 'vg', 'bhavcopy'];

    /** @var array<int, int> */
    public const PAGE_SIZES = [25, 50, 100, 250];

    public function __construct(
        protected DataArchiveService $archiveService,
        protected DailyAnalysisService $dailyService
    ) {}

    /**
     * Display the Archives Manager dashboard.
     */
    public function index(Request $request)
    {
        // 1. Ensure all historical dates from Daily52wHigh exist in DataArchive
        $distinctDates = Daily52wHigh::selectRaw('trade_date, count(*) as count_52wh')
            ->groupBy('trade_date')
            ->orderBy('trade_date', 'desc')
            ->get();

        foreach ($distinctDates as $d) {
            $formattedDate = date_create($d->trade_date)->format('Y-m-d');
            $vgCount = DailyVolumeGainer::where('trade_date', $formattedDate)->count();

            if (! DataArchive::whereDate('trade_date', $formattedDate)->exists()) {
                DataArchive::create([
                    'trade_date' => $formattedDate,
                    'source' => 'HISTORICAL_IMPORT',
                    'total_52wh' => $d->count_52wh,
                    'total_vg' => $vgCount,
                    'status' => 'COMPLETE',
                    'notes' => 'Imported snapshot from historical trading dataset',
                ]);
            }
        }

        $filters = $this->filters($request);
        $archives = $this->filteredArchives($filters)->paginate($filters['per_page'])->withQueryString();

        $statuses = DataArchive::query()->whereNotNull('status')->distinct()->orderBy('status')->pluck('status');
        $totalArchives = DataArchive::count();
        $completeArchives = DataArchive::where('status', 'COMPLETE')->count();
        $totalArchived52wh = DataArchive::sum('total_52wh');
        $totalArchivedVg = DataArchive::sum('total_vg');

        return view('archives.index', compact(
            'archives',
            'totalArchives',
            'completeArchives',
            'totalArchived52wh',
            'totalArchivedVg',
            'filters',
            'statuses'
        ));
    }

    /**
     * One ZIP of every archived file for the dates ticked on the page, or for all dates matching the filters.
     */
    public function bulkDownload(Request $request): BinaryFileResponse|RedirectResponse
    {
        $validated = $request->validate([
            'dates' => ['sometimes', 'array', 'max:2000'],
            'dates.*' => ['date_format:Y-m-d'],
            'types' => ['sometimes', 'array'],
            'types.*' => [Rule::in(self::FILE_TYPES)],
        ]);
        $types = $validated['types'] ?? self::FILE_TYPES;
        $query = isset($validated['dates'])
            ? DataArchive::query()->whereIn(DB::raw('DATE(trade_date)'), $validated['dates'])->orderBy('trade_date', 'desc')
            : $this->filteredArchives($this->filters($request));
        $dates = $query->pluck('trade_date')->map(fn ($date): string => date_create((string) $date)->format('Y-m-d'))->unique()->values();

        if ($dates->isEmpty()) {
            return redirect()->route('archives.index', $request->except(['dates', 'types']))->with('error', 'No archived dates match, so there was nothing to download.');
        }

        set_time_limit(600);
        $path = tempnam(sys_get_temp_dir(), 'archives');
        $zip = new ZipArchive;
        abort_unless($zip->open($path, ZipArchive::OVERWRITE) === true, 500, 'Could not create the ZIP file.');

        $manifest = ['trade_date,52wh,vg,bhavcopy'];
        foreach ($dates as $date) {
            $included = [];
            foreach ($types as $type) {
                $content = $this->archiveContent($date, $type);
                if ($content === null || $content === '') {
                    $included[$type] = 'no';

                    continue;
                }
                $zip->addFromString("{$date}/{$type}_{$date}.".($type === 'bhavcopy' ? 'csv' : 'json'), $content);
                $included[$type] = 'yes';
            }
            $manifest[] = implode(',', [$date, $included['52wh'] ?? '-', $included['vg'] ?? '-', $included['bhavcopy'] ?? '-']);
        }
        $zip->addFromString('manifest.csv', implode('
', $manifest).'
');
        $zip->close();

        $name = $dates->count() === 1
            ? "archives_{$dates->first()}.zip"
            : "archives_{$dates->last()}_to_{$dates->first()}.zip";

        return response()->download($path, $name, ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /**
     * @return array{status: string, from: string|null, to: string|null, per_page: int}
     */
    private function filters(Request $request): array
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'max:20'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', Rule::in(self::PAGE_SIZES)],
        ]);

        return [
            'status' => $validated['status'] ?? 'ALL',
            'from' => $validated['from'] ?? null,
            'to' => $validated['to'] ?? null,
            'per_page' => (int) ($validated['per_page'] ?? self::PAGE_SIZES[0]),
        ];
    }

    /**
     * @param  array{status: string, from: string|null, to: string|null, per_page: int}  $filters
     * @return Builder<DataArchive>
     */
    private function filteredArchives(array $filters): Builder
    {
        return DataArchive::query()
            ->when($filters['status'] !== 'ALL', fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['from'], fn (Builder $query, string $from) => $query->whereDate('trade_date', '>=', $from))
            ->when($filters['to'], fn (Builder $query, string $to) => $query->whereDate('trade_date', '<=', $to))
            ->orderBy('trade_date', 'desc');
    }

    /**
     * View or download raw JSON/CSV file for an archive date.
     */
    public function viewFile(string $tradeDate, string $type)
    {
        $raw = $this->archiveContent($tradeDate, $type);
        if ($raw === null && $type === 'bhavcopy') {
            $raw = "No raw Bhavcopy file cached for {$tradeDate}.";
        }
        abort_if($raw === null, 404);

        $contentType = ($type === 'bhavcopy') ? 'text/csv' : 'application/json';

        return response($raw, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => "inline; filename=\"{$type}_{$tradeDate}.".($type === 'bhavcopy' ? 'csv' : 'json').'"',
        ]);
    }

    public function downloadFile(string $tradeDate, string $type)
    {
        $raw = $this->archiveContent($tradeDate, $type);
        abort_if($raw === null, 404, 'No archived file is available for this date.');

        $extension = $type === 'bhavcopy' ? 'csv' : 'json';
        $contentType = $type === 'bhavcopy' ? 'text/csv; charset=UTF-8' : 'application/json; charset=UTF-8';

        return response($raw, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => "attachment; filename=\"{$type}_{$tradeDate}.{$extension}\"",
        ]);
    }

    private function archiveContent(string $tradeDate, string $type): ?string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $tradeDate);
        abort_unless(
            in_array($type, ['52wh', 'vg', 'bhavcopy'], true)
                && $date !== false
                && $date->format('Y-m-d') === $tradeDate,
            404
        );

        $raw = $this->archiveService->getRawContent($tradeDate, $type);
        if ($raw !== null && $raw !== '') {
            return $raw;
        }

        if ($type === '52wh') {
            $rows = Daily52wHigh::with('stock')
                ->whereDate('trade_date', $tradeDate)
                ->get()
                ->map(function ($record) {
                    return [
                        'symbol' => $record->stock->symbol ?? '',
                        'company' => $record->stock->company_name ?? '',
                        'ltp' => (float) $record->ltp,
                        'new52WHL' => (float) $record->high_price,
                        'prevClose' => (float) $record->prev_close,
                        'pChange' => (float) $record->p_change,
                        'consecutiveDays' => (int) $record->consecutive_days,
                        'appearances30d' => (int) $record->total_appearances_30d,
                    ];
                });

            return json_encode(
                ['trade_date' => $tradeDate, 'count' => $rows->count(), 'data' => $rows],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );
        }

        if ($type === 'vg') {
            $rows = DailyVolumeGainer::with('stock')
                ->whereDate('trade_date', $tradeDate)
                ->get()
                ->map(function ($record) {
                    return [
                        'symbol' => $record->stock->symbol ?? '',
                        'volume' => (int) $record->volume,
                        'week1Change' => (float) $record->week1_change,
                        'week2Change' => (float) $record->week2_change,
                        'ltp' => (float) $record->ltp,
                        'turnoverLakhs' => (float) $record->turnover_lakhs,
                        'confidence' => $record->confidence,
                    ];
                });

            return json_encode(
                ['trade_date' => $tradeDate, 'count' => $rows->count(), 'data' => $rows],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );
        }

        return null;
    }

    /**
     * Trigger re-analysis for an archived date.
     */
    public function reAnalyze(string $tradeDate)
    {
        $res = $this->dailyService->runDailyAnalysis($tradeDate);

        return redirect()->route('archives.index')
            ->with('success', "Re-analyzed {$tradeDate}: 52WH: {$res['52wh_count']}, VG: {$res['vg_count']}, Status: {$res['status']}");
    }
}
