<?php

namespace App\Http\Controllers;

use App\Models\Daily52wHigh;
use App\Models\DailyVolumeGainer;
use App\Models\Stock;
use App\Services\Archives\ArchiveFileParser;
use App\Services\DailyAnalysisService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;

/**
 * Data Archives > Import a missed day (admin only): upload the NSE 52-week-high and/or volume-gainer
 * file (JSON, CSV or Excel) for a date, check a preview, then add the stocks not stored yet. Stocks
 * already stored for that date are kept as they are.
 */
class ArchiveImportController extends Controller
{
    private const PENDING_MINUTES = 30;

    public function preview(Request $request, ArchiveFileParser $parser, DailyAnalysisService $daily): View|RedirectResponse
    {
        $validated = $request->validate([
            'trade_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'file_52wh' => ['nullable', 'required_without:file_vg', 'file', 'max:5120', 'extensions:json,txt,csv,xlsx'],
            'file_vg' => ['nullable', 'required_without:file_52wh', 'file', 'max:5120', 'extensions:json,txt,csv,xlsx'],
        ], [
            'file_52wh.required_without' => 'Choose a 52-week-high file, a volume-gainer file, or both.',
            'file_vg.required_without' => 'Choose a 52-week-high file, a volume-gainer file, or both.',
        ]);
        $date = $validated['trade_date'];
        $token = (string) Str::uuid();
        $pendingDir = storage_path("app/archive-imports/{$token}");

        $parts = [];
        foreach (['52wh' => 'file_52wh', 'vg' => 'file_vg'] as $type => $field) {
            /** @var UploadedFile|null $file */
            $file = $request->file($field);
            if ($file === null) {
                continue;
            }
            try {
                $parsed = $parser->parse($file->getRealPath(), $file->getClientOriginalName(), $type);
            } catch (RuntimeException $exception) {
                return back()->withInput()->withErrors([$field => $exception->getMessage()]);
            }

            File::ensureDirectoryExists($pendingDir);
            $storedName = $type.'_'.Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)).'.'.strtolower($file->getClientOriginalExtension());
            $file->move($pendingDir, $storedName);

            $stored = $daily->storedSymbols($type === '52wh' ? Daily52wHigh::class : DailyVolumeGainer::class, $date);
            $new = array_values(array_filter($parsed['rows'], fn (array $row): bool => ! isset($stored[$row['symbol']])));
            $known = Stock::query()->whereIn('symbol', array_column($new, 'symbol'))->pluck('symbol')->flip();
            $parts[$type] = [
                'label' => ArchiveFileParser::TYPES[$type],
                'file' => $file->getClientOriginalName(),
                'stored_file' => $storedName,
                'rows' => $parsed['rows'],
                'total' => count($parsed['rows']),
                'new' => count($new),
                'kept' => count($parsed['rows']) - count($new),
                'already_stored' => count($stored),
                'unknown' => count(array_filter($new, fn (array $row): bool => ! isset($known[$row['symbol']]))),
                'unreadable' => $parsed['unreadable'],
                'file_date' => $parsed['file_date'],
                'sample' => array_slice($new, 0, 8),
            ];
        }

        Cache::put($this->cacheKey($token), ['date' => $date, 'parts' => $parts, 'user_id' => $request->user()->id], now()->addMinutes(self::PENDING_MINUTES));

        return view('archives.import-preview', ['token' => $token, 'date' => $date, 'parts' => $parts]);
    }

    public function store(Request $request, DailyAnalysisService $daily): RedirectResponse
    {
        $validated = $request->validate(['token' => ['required', 'uuid']]);
        $pending = Cache::pull($this->cacheKey($validated['token']));
        if (! is_array($pending) || ($pending['user_id'] ?? null) !== $request->user()->id) {
            return redirect()->route('archives.index')->with('error', 'That preview has expired. Please upload the file again.');
        }

        $date = $pending['date'];
        $parts = $pending['parts'];
        $names = implode(' and ', array_map(fn (array $part): string => $part['file'], $parts));
        $result = $daily->mergeArchiveRows(
            $date,
            $parts['52wh']['rows'] ?? [],
            $parts['vg']['rows'] ?? [],
            'Added from uploaded file '.$names.' by '.$request->user()->email.' on '.now()->timezone('Asia/Kolkata')->format('j M Y, g:i A').'.'
        );

        // Keep the uploaded files with the day's archive.
        $pendingDir = storage_path("app/archive-imports/{$validated['token']}");
        $uploadDir = storage_path("app/archives/{$date}/uploads");
        File::ensureDirectoryExists($uploadDir);
        foreach ($parts as $part) {
            if (File::exists("{$pendingDir}/{$part['stored_file']}")) {
                File::move("{$pendingDir}/{$part['stored_file']}", $uploadDir.'/'.now()->format('Ymd_His').'_'.$part['stored_file']);
            }
        }
        File::deleteDirectory($pendingDir);

        $summary = collect([
            isset($parts['52wh']) ? "{$result['52wh_added']} 52-week highs added ({$result['52wh_kept']} already stored, kept)" : null,
            isset($parts['vg']) ? "{$result['vg_added']} volume gainers added ({$result['vg_kept']} already stored, kept)" : null,
            $result['streaks_recounted'] > 0 ? "{$result['streaks_recounted']} streaks on later days recounted" : null,
        ])->filter()->implode('; ');

        return redirect()->route('archives.index')->with('success', Carbon::parse($date)->format('j M Y').': '.$summary.'.');
    }

    private function cacheKey(string $token): string
    {
        return "archive-import.{$token}";
    }
}
