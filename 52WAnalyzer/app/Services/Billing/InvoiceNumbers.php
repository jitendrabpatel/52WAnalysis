<?php

namespace App\Services\Billing;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GST invoice numbers: consecutive within each Indian financial year (April to March), at most 16
 * characters, e.g. IQ/26-27/00001. Only successful payments take a number, so there are no gaps.
 * Call inside a database transaction.
 */
class InvoiceNumbers
{
    public function next(?Carbon $date = null): string
    {
        $date ??= now('Asia/Kolkata');
        $startYear = $date->month >= 4 ? $date->year : $date->year - 1;
        $financialYear = sprintf('%02d-%02d', $startYear % 100, ($startYear + 1) % 100);
        $key = "billing.invoice_counter.{$financialYear}";

        // Lock the counter row so two payments finishing together cannot take the same number.
        DB::table('app_settings')->insertOrIgnore(['key' => $key, 'value' => '0', 'description' => 'Last invoice number used in this financial year', 'created_at' => now(), 'updated_at' => now()]);
        $current = (int) DB::table('app_settings')->where('key', $key)->lockForUpdate()->value('value');
        $next = $current + 1;
        DB::table('app_settings')->where('key', $key)->update(['value' => (string) $next, 'updated_at' => now()]);

        return sprintf('%s/%s/%05d', config('billing.invoice_prefix', 'IQ'), $financialYear, $next);
    }
}
