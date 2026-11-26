<?php

namespace App\Http\Controllers;

use App\Models\Daily52wHigh;
use App\Models\DailyVolumeGainer;
use App\Models\DataArchive;
use App\Services\DailyAnalysisService;
use App\Services\DataArchiveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;

class ArchiveController extends Controller
{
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

        $query = DataArchive::orderBy('trade_date', 'desc');

        if ($status = $request->get('status')) {
            if ($status !== 'ALL') {
                $query->where('status', $status);
            }
        }

        $archives = $query->paginate(25)->withQueryString();

        $totalArchives = DataArchive::count();
        $completeArchives = DataArchive::where('status', 'COMPLETE')->count();
        $totalArchived52wh = DataArchive::sum('total_52wh');
        $totalArchivedVg = DataArchive::sum('total_vg');

        return view('archives.index', compact(
            'archives',
            'totalArchives',
            'completeArchives',
            'totalArchived52wh',
            'totalArchivedVg'
        ));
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
