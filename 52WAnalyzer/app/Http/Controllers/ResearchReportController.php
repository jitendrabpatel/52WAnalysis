<?php

namespace App\Http\Controllers;

use App\Http\Concerns\RespondsWithJson;
use App\Jobs\ReadResearchDocuments;
use App\Models\Stock;
use App\Services\Research\DocumentAnalyst;
use App\Services\Research\ResearchAnalyst;
use App\Services\Research\ResearchDocuments;
use App\Services\Research\ResearchReportDocx;
use App\Services\Research\ResearchReports;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Institutional-style research reports per stock: view, generate (or refresh) and download as Word.
 * The numbers are ready at once; the annual report and call transcripts are read in the background
 * and the report is regenerated with what they say.
 */
class ResearchReportController extends Controller
{
    use RespondsWithJson;

    public function show(Request $request, Stock $stock, ResearchReports $reports, ResearchDocuments $documents, DocumentAnalyst $analyst): View
    {
        $latest = $reports->latest($stock);

        return view('research.show', [
            'stock' => $stock,
            'report' => $latest ? $reports->visibleTo($latest['payload'], $request->user()) : null,
            'generatedAt' => $latest ? Carbon::parse($latest['created_at']) : null,
            'stale' => $latest === null || Carbon::parse($latest['created_at'])->lt(now()->subDays(ResearchReports::FRESH_FOR_DAYS)),
            'reading' => $this->progress($stock, $documents),
            'documentsReadable' => $analyst->isAvailable(),
        ]);
    }

    public function generate(Request $request, Stock $stock, ResearchReports $reports, ResearchDocuments $documents, ResearchAnalyst $analyst): RedirectResponse
    {
        @set_time_limit(180);
        $reports->generate($stock, $request->user(), $request->boolean('refresh'));

        $message = 'Report generated from the latest published data.';
        if ($documents->needsReading($stock) || $analyst->needsAnalysis($stock)) {
            $documents->queue($stock);
            Cache::put(ReadResearchDocuments::busyKey($stock->id), true, now()->addMinutes(40));
            ReadResearchDocuments::dispatch($stock->id, $request->user()?->id);
            $message .= ' The AI analyst is now reading the annual report and call transcripts and writing its analysis; the report updates in a few minutes.';
        }

        return redirect()->route('research.show', $stock->symbol)->with('status', $message);
    }

    public function status(Stock $stock, ResearchDocuments $documents): JsonResponse
    {
        return $this->jsonSuccess($this->progress($stock, $documents));
    }

    /**
     * Document reading progress, plus whether the analyst pass is still running.
     *
     * @return array{total: int, done: int, reading: bool, failed: array<int, string>, analysing: bool}
     */
    private function progress(Stock $stock, ResearchDocuments $documents): array
    {
        $progress = $documents->progress($stock);
        $analysing = (bool) Cache::get(ReadResearchDocuments::busyKey($stock->id), false);

        return ['reading' => $progress['reading'] || $analysing, 'analysing' => $analysing] + $progress;
    }

    public function download(Request $request, Stock $stock, ResearchReports $reports, ResearchReportDocx $docx): BinaryFileResponse|RedirectResponse
    {
        $latest = $reports->latest($stock);
        if ($latest === null) {
            return redirect()->route('research.show', $stock->symbol)->with('status', 'Generate the report first.');
        }

        $report = $reports->visibleTo($latest['payload'], $request->user());
        $path = $docx->write($report, tempnam(sys_get_temp_dir(), 'report').'.docx');
        $name = Str::slug($stock->symbol).'-research-report-'.Carbon::parse($latest['created_at'])->format('Y-m-d').'.docx';

        return response()->download($path, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])->deleteFileAfterSend();
    }
}
