<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "Your plan ends in N days" (or "has ended"), with a renew link.
 */
class SubscriptionReminderMail extends Mailable
{
    public function __construct(public readonly User $user, public readonly int $daysLeft) {}

    public function envelope(): Envelope
    {
        $plan = config('plans.plans.'.$this->user->subscription_tier.'.name', 'Your');

        return new Envelope(subject: $this->daysLeft > 0
            ? "{$plan} plan ends in {$this->daysLeft} ".($this->daysLeft === 1 ? 'day' : 'days').': renew to keep access'
            : "{$plan} plan has ended: renew to continue");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.subscription-reminder');
    }
}
