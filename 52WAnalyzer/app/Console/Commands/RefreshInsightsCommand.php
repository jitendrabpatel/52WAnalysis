<?php

namespace App\Console\Commands;

use App\Models\PortfolioTransaction;
use App\Models\Stock;
use App\Services\Insights\InsightRefresher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('insights:refresh {--symbol=* : Only these symbols} {--limit=200 : Maximum stocks}')]
#[Description('Refresh deals, news, sentiment and 360 reports for every stock held in a portfolio')]
class RefreshInsightsCommand extends Command
{
    public function handle(InsightRefresher $refresher): int
    {
        $symbols = array_map('strtoupper', (array) $this->option('symbol'));

        $stocks = Stock::query()
            ->when($symbols !== [], fn ($query) => $query->whereIn('symbol', $symbols))
            ->when($symbols === [], fn ($query) => $query->whereIn('id', PortfolioTransaction::query()->where('asset_type', 'EQUITY')->whereNotNull('stock_id')->select('stock_id')->distinct()))
            ->limit((int) $this->option('limit'))
            ->get();

        if ($stocks->isEmpty()) {
            $this->info('No held stocks to refresh.');

            return self::SUCCESS;
        }

        $bar = $this->output->createProgressBar($stocks->count());
        $result = $refresher->refresh($stocks, function (string $stage, int $done, int $total) use ($bar): void {
            if ($stage === 'Building reports') {
                $bar->setProgress($done);
            }
        });
        $bar->finish();
        $this->newLine();

        $this->info("Refreshed {$result['stocks']} stocks: {$result['new_headlines']} new headlines ({$result['classified_by_model']} scored by the model, {$result['classified_by_rules']} by rules).");
        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }

        return self::SUCCESS;
    }
}
