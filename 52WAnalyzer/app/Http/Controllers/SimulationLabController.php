<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientCreditsException;
use App\Http\Concerns\RespondsWithJson;
use App\Http\Requests\SimulationParametersRequest;
use App\Models\SimulationRun;
use App\Models\Stock;
use App\Services\ArchiveMarketDataService;
use App\Services\CreditService;
use App\Services\SimulationCostCalculator;
use App\Services\SimulationEngine;
use App\Services\SimulationParameters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SimulationLabController extends Controller
{
    use RespondsWithJson;

    /**
     * One-click starting points. Loading a preset is free; only running costs credits.
     *
     * @var array<string, array{label: string, description: string, values: array<string, mixed>}>
     */
    private const PRESETS = [
        'momentum_swing' => [
            'label' => 'Momentum swing',
            'description' => '52-week highs, 5-session hold, 5% stop, 10% target.',
            'values' => ['universe' => '52WH', 'hold_sessions' => 5, 'stop_loss_pct' => 5, 'target_pct' => 10],
        ],
        'volume_breakout' => [
            'label' => 'Volume breakout',
            'description' => 'Confluence signals on 2x average volume with a 5% trailing stop.',
            'values' => ['universe' => 'BOTH', 'hold_sessions' => 10, 'min_volume_ratio' => 2, 'volume_avg_sessions' => 10, 'trailing_stop_pct' => 5],
        ],
        'reemergence' => [
            'label' => 'Re-emergence',
            'description' => 'Stocks returning after 10+ quiet sessions, 15-session hold, 7% stop.',
            'values' => ['universe' => '52WH', 'reemergence_min_gap' => 10, 'hold_sessions' => 15, 'stop_loss_pct' => 7],
        ],
        'btst' => [
            'label' => 'BTST',
            'description' => 'Buy the close, sell the next close. Pure overnight edge.',
            'values' => ['universe' => '52WH', 'hold_sessions' => 1],
        ],
    ];

    public function index(
        Request $request,
        CreditService $credits,
        SimulationEngine $engine,
        SimulationCostCalculator $calculator,
        ArchiveMarketDataService $marketData,
    ): View {
        $user = $request->user();
        $credits->ensureAllowances($user);
        $user->refresh();

        $dates = $marketData->settledTradingDates();
        $maxDate = $dates === [] ? now()->toDateString() : end($dates);
        $minDate = $dates[0] ?? $maxDate;

        $values = array_merge([
            'universe' => '52WH',
            'from_date' => max($minDate, date('Y-m-d', strtotime($maxDate.' -60 days'))),
            'to_date' => $maxDate,
            'market_category' => Stock::DEFAULT_MARKET_CATEGORY,
            'exclude_sme' => 1,
            'exclude_uc' => 1,
            'capital' => 10000,
            'entry_mode' => 'signal_close',
            'min_consecutive_days' => 0,
            'min_p_change' => null,
            'max_p_change' => null,
            'volume_avg_sessions' => 10,
            'min_volume_ratio' => null,
            'reemergence_min_gap' => 0,
            'hold_sessions' => 5,
            'stop_loss_pct' => null,
            'target_pct' => null,
            'trailing_stop_pct' => null,
            'sweep_hold' => '',
            'sweep_stop_loss' => '',
            'sweep_target' => '',
        ], $request->only([
            'universe', 'from_date', 'to_date', 'market_category', 'exclude_sme', 'exclude_uc', 'capital', 'entry_mode',
            'min_consecutive_days', 'min_p_change', 'max_p_change', 'volume_avg_sessions', 'min_volume_ratio',
            'reemergence_min_gap', 'hold_sessions', 'stop_loss_pct', 'target_pct', 'trailing_stop_pct',
            'sweep_hold', 'sweep_stop_loss', 'sweep_target',
        ]));
        foreach (['sweep_hold', 'sweep_stop_loss', 'sweep_target'] as $axis) {
            if (is_array($values[$axis])) {
                $values[$axis] = implode(', ', $values[$axis]);
            }
        }

        return view('simulation_lab.index', [
            'values' => $values,
            'presets' => self::PRESETS,
            'marketCategories' => Stock::MARKET_CATEGORIES,
            'minDate' => $minDate,
            'maxDate' => $maxDate,
            'balance' => (int) $user->credit_balance,
            'isExempt' => $credits->isExempt($user),
            'recentRuns' => $user->simulationRuns()->limit(10)->get(),
            'baseCost' => (int) config('credits.cost.base'),
        ]);
    }

    /**
     * Free: price the run and report how many signals it would use.
     */
    public function quote(
        SimulationParametersRequest $request,
        CreditService $credits,
        SimulationEngine $engine,
        SimulationCostCalculator $calculator,
    ): JsonResponse {
        $parameters = $request->simulationParameters();
        $preview = $engine->preview($parameters);
        $quote = $calculator->quote($parameters, $preview['sessions_in_range']);
        $user = $request->user();
        $alreadyRun = $this->existingRun($user->id, $parameters, $preview['data_through']) !== null;
        $exempt = $credits->isExempt($user);

        return $this->jsonSuccess([
            'cost' => $alreadyRun || $exempt ? 0 : $quote['total'],
            'list_cost' => $quote['total'],
            'lines' => $quote['lines'],
            'already_run' => $alreadyRun,
            'exempt' => $exempt,
            'balance' => (int) $user->credit_balance,
            'affordable' => $exempt || $alreadyRun || $user->credit_balance >= $quote['total'],
            'signal_count' => $preview['signal_count'],
            'filtered' => $preview['filtered'],
            'sessions_in_range' => $preview['sessions_in_range'],
        ]);
    }

    public function run(
        SimulationParametersRequest $request,
        CreditService $credits,
        SimulationEngine $engine,
        SimulationCostCalculator $calculator,
    ): RedirectResponse {
        $user = $request->user();
        $parameters = $request->simulationParameters();
        $dataThrough = $engine->dataThrough();

        // The same parameters on the same data give the same answer: never charge twice.
        $existing = $this->existingRun($user->id, $parameters, $dataThrough);
        if ($existing !== null) {
            return redirect()->route('simulation-lab.show', $existing)
                ->with('info', 'You already ran these exact parameters on the current data, so no credits were charged.');
        }

        $quote = $calculator->quote($parameters, $engine->sessionsInRange($parameters->fromDate, $parameters->toDate));
        $cost = $credits->isExempt($user) ? 0 : $quote['total'];
        if ($user->credit_balance < $cost) {
            return $this->insufficientCredits($quote['total'], (int) $user->credit_balance);
        }

        $result = $engine->run($parameters);
        if ($result['signal_count'] === 0) {
            return back()->withInput()->with('warning', 'No signals matched these filters, so nothing was run and no credits were charged. Loosen a filter and try again.');
        }

        try {
            $run = DB::transaction(function () use ($credits, $user, $cost, $parameters, $result, $dataThrough): SimulationRun {
                $spend = $credits->spend($user, $cost, 'Simulation run', ['universe' => $parameters->universe]);

                $run = SimulationRun::query()->create([
                    'user_id' => $user->id,
                    'params_hash' => $parameters->hash($dataThrough),
                    'parameters' => $parameters->toArray(),
                    'credits_spent' => $cost,
                    'signal_count' => $result['signal_count'],
                    'result' => $result,
                    'data_through' => $dataThrough,
                ]);
                $spend?->update(['description' => "Simulation run #{$run->id}", 'meta' => ['run_id' => $run->id]]);

                return $run;
            });
        } catch (InsufficientCreditsException $exception) {
            return $this->insufficientCredits($exception->required, $exception->available);
        }

        return redirect()->route('simulation-lab.show', $run)
            ->with('success', $cost > 0 ? "Simulation complete. {$cost} credits were used." : 'Simulation complete.');
    }

    public function show(Request $request, SimulationRun $run): View
    {
        $this->authorizeRun($request, $run);

        return view('simulation_lab.show', [
            'run' => $run,
            'result' => $run->result,
            'parameters' => $run->parameters,
            'rerunQuery' => $this->rerunQuery($run->parameters),
        ]);
    }

    public function export(Request $request, SimulationRun $run): StreamedResponse
    {
        $this->authorizeRun($request, $run);
        $trades = $run->result['trades'] ?? [];

        return response()->streamDownload(function () use ($trades): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Symbol', 'Entry Date', 'Entry Price', 'Quantity', 'Exit Date', 'Exit Price', 'Exit Reason', 'P&L', 'P&L %', 'Status'], ',', '"', '\\');
            foreach ($trades as $trade) {
                fputcsv($handle, [
                    $trade['symbol'], $trade['entry_date'], $trade['entry_price'], $trade['quantity'],
                    $trade['exit_date'], $trade['exit_price'], $trade['exit_reason'], $trade['pnl'], $trade['pnl_pct'], $trade['status'],
                ], ',', '"', '\\');
            }
            fclose($handle);
        }, "simulation-run-{$run->id}.csv", ['Content-Type' => 'text/csv']);
    }

    private function existingRun(int $userId, SimulationParameters $parameters, ?string $dataThrough): ?SimulationRun
    {
        return SimulationRun::query()
            ->where('user_id', $userId)
            ->where('params_hash', $parameters->hash($dataThrough))
            ->latest('id')
            ->first();
    }

    private function insufficientCredits(int $required, int $available): RedirectResponse
    {
        return redirect()->route('credits.index')
            ->with('error', "This run needs {$required} credits and you have {$available}. Add credits to continue.");
    }

    private function authorizeRun(Request $request, SimulationRun $run): void
    {
        abort_unless($run->user_id === $request->user()->id || $request->user()->role === 'admin', 404);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function rerunQuery(array $parameters): array
    {
        foreach (['sweep_hold', 'sweep_stop_loss', 'sweep_target'] as $axis) {
            $parameters[$axis] = implode(',', $parameters[$axis] ?? []);
        }

        return array_filter($parameters, static fn (mixed $value): bool => $value !== null && $value !== '');
    }
}
