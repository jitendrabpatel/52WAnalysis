<?php

namespace App\Console\Commands;

use App\Models\CreditTransaction;
use App\Models\User;
use App\Services\CreditService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('credits:grant {email : The user\'s email address} {credits : Number of credits to add} {--note= : Reason recorded in the ledger}')]
#[Description('Add Simulation Lab credits to a user (support gestures, offline payments, promotions)')]
class GrantCreditsCommand extends Command
{
    public function handle(CreditService $credits): int
    {
        $user = User::query()->where('email', $this->argument('email'))->first();
        if ($user === null) {
            $this->error('No user with that email address.');

            return self::FAILURE;
        }

        $amount = (int) $this->argument('credits');
        if ($amount < 1) {
            $this->error('Credits must be a positive whole number.');

            return self::FAILURE;
        }

        $transaction = $credits->grant(
            $user,
            $amount,
            CreditTransaction::TYPE_ADMIN_GRANT,
            (string) ($this->option('note') ?: 'Granted by support'),
            'admin-'.now()->format('YmdHisu'),
        );

        $this->info("Added {$amount} credits. New balance: {$transaction->balance_after}.");

        return self::SUCCESS;
    }
}
