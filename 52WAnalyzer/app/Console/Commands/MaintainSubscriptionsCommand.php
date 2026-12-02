<?php

namespace App\Console\Commands;

use App\Mail\SubscriptionReminderMail;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

#[Signature('subscriptions:maintain')]
#[Description('Email renewal reminders before paid plans end, and mark ended plans as expired')]
class MaintainSubscriptionsCommand extends Command
{
    public function handle(): int
    {
        $reminded = 0;
        foreach ((array) config('billing.reminder_days', [7, 1]) as $days) {
            $users = User::query()
                ->where('subscription_status', 'ACTIVE')
                ->whereNotNull('subscription_tier')
                ->whereBetween('subscription_ends_at', [now()->addDays($days - 1), now()->addDays($days)])
                ->get();
            foreach ($users as $user) {
                $reminded += $this->notifyOnce($user, "reminder_{$days}", $days);
            }
        }

        $expired = 0;
        $ended = User::query()->where('subscription_status', 'ACTIVE')->where('role', '!=', 'admin')
            ->whereNotNull('subscription_ends_at')->where('subscription_ends_at', '<', now())->get();
        foreach ($ended as $user) {
            $user->forceFill(['subscription_status' => 'EXPIRED'])->save();
            $this->notifyOnce($user, 'expired', 0);
            $expired++;
        }

        $this->info("Sent {$reminded} renewal reminders; marked {$expired} plans as expired.");

        return self::SUCCESS;
    }

    /**
     * Email the user and record it, once per plan end date.
     */
    private function notifyOnce(User $user, string $action, int $daysLeft): int
    {
        $already = DB::table('subscription_events')->where('user_id', $user->id)->where('action', $action)
            ->where('ends_at', $user->subscription_ends_at)->exists();
        if ($already) {
            return 0;
        }

        DB::table('subscription_events')->insert([
            'user_id' => $user->id,
            'action' => $action,
            'plan_tier' => $user->subscription_tier,
            'billing_cycle' => $user->billing_cycle,
            'ends_at' => $user->subscription_ends_at,
            'notes' => $daysLeft > 0 ? "Reminder {$daysLeft} days before the plan ends" : 'Plan ended',
            'created_at' => now(),
        ]);

        try {
            Mail::to($user->email)->send(new SubscriptionReminderMail($user, $daysLeft));
        } catch (Throwable $exception) {
            report($exception);
        }

        return 1;
    }
}
