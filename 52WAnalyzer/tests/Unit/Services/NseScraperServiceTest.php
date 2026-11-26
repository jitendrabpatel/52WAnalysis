<?php

namespace Tests\Unit\Services;

use App\Services\NseScraperService;
use PHPUnit\Framework\TestCase;

class NseScraperServiceTest extends TestCase
{
    public function test_bhavcopy_parser_includes_supported_sme_and_fund_series(): void
    {
        $csv = implode("\n", [
            'SYMBOL,SERIES,OPEN_PRICE,HIGH_PRICE,LOW_PRICE,CLOSE_PRICE,TTL_TRD_QNTY,TTL_TRD_VAL',
            'MAIN,EQ,10,12,9,11,1000,11000',
            'SMALL,SM,10,12,9,11,1000,11000',
            'SME,ST,10,12,9,11,1000,11000',
            'FUND,ETF,10,12,9,11,1000,11000',
            'UNSUPPORTED,ZZ,10,12,9,11,1000,11000',
        ]);

        $rows = (new NseScraperService)->parseBhavcopyCsv($csv);

        $this->assertSame(['MAIN', 'SMALL', 'SME', 'FUND'], array_column($rows, 'symbol'));
    }
}
