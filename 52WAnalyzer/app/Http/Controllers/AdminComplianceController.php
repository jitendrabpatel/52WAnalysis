<?php

namespace App\Http\Controllers;

use App\Services\Compliance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin > Compliance: the SEBI mode in force, what registered mode still needs, the Research Analyst's
 * declared holdings, client onboarding and the permanent log of every recommendation shown to clients.
 */
class AdminComplianceController extends Controller
{
    public function index(Compliance $compliance): View
    {
        $ra = config('compliance.research_analyst');

        return view('admin.compliance.index', [
            'mode' => (string) config('compliance.mode'),
            'isRegistered' => $compliance->isRegistered(),
            'checks' => [
                ['label' => 'Research Analyst name', 'env' => 'RA_NAME', 'ok' => filled($ra['name'])],
                ['label' => 'SEBI registration number', 'env' => 'RA_REGISTRATION_NUMBER', 'ok' => filled($ra['registration_number'])],
                ['label' => 'BSE (RAASB) enlistment number', 'env' => 'RA_BSE_ENLISTMENT_NUMBER', 'ok' => filled($ra['bse_enlistment_number'])],
                ['label' => 'Registration valid until', 'env' => 'RA_REGISTRATION_VALID_UNTIL', 'ok' => filled($ra['registration_valid_until'])],
                ['label' => 'Registered address', 'env' => 'RA_ADDRESS', 'ok' => filled($ra['address'])],
                ['label' => 'Compliance officer name and email', 'env' => 'RA_COMPLIANCE_OFFICER_NAME / _EMAIL', 'ok' => filled($ra['compliance_officer']['name']) && filled($ra['compliance_officer']['email'])],
                ['label' => 'Grievance email', 'env' => 'RA_GRIEVANCE_EMAIL', 'ok' => filled($ra['grievance_email'])],
            ],
            'heldSymbols' => $compliance->heldSymbols(),
            'logs' => DB::table('recommendation_logs')
                ->join('stocks', 'stocks.id', '=', 'recommendation_logs.stock_id')
                ->orderByDesc('recommendation_logs.id')
                ->select('recommendation_logs.*', 'stocks.symbol')
                ->paginate(50),
            'clientCount' => DB::table('client_agreements')->where('terms_version', config('compliance.client_terms_version'))->distinct()->count('user_id'),
        ]);
    }

    public function updateHoldings(Request $request, Compliance $compliance): RedirectResponse
    {
        $validated = $request->validate(['symbols' => ['nullable', 'string', 'max:5000']]);
        $compliance->setHeldSymbols(preg_split('/[\s,]+/', (string) ($validated['symbols'] ?? '')) ?: []);

        return back()->with('success', 'Holdings declaration saved. It is shown with every recommendation on these stocks.');
    }

    public function exportLog(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'published_at', 'kind', 'symbol', 'reference', 'ra_registration_number', 'content_hash', 'payload']);
            DB::table('recommendation_logs')
                ->join('stocks', 'stocks.id', '=', 'recommendation_logs.stock_id')
                ->orderBy('recommendation_logs.id')
                ->select('recommendation_logs.*', 'stocks.symbol')
                ->chunk(500, function ($rows) use ($out): void {
                    foreach ($rows as $row) {
                        fputcsv($out, [$row->id, $row->published_at, $row->kind, $row->symbol, $row->reference, $row->ra_registration_number, $row->content_hash, $row->payload]);
                    }
                });
            fclose($out);
        }, 'recommendation-log-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
