<?php

namespace App\Mail;

use App\Models\Payment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Sent once a subscription payment is confirmed, with a link to the printable receipt / tax invoice.
 */
class PaymentReceiptMail extends Mailable
{
    public function __construct(public readonly Payment $payment) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Payment received: '.config('plans.plans.'.$this->payment->plan_tier.'.name').' plan, invoice '.$this->payment->invoice_number);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.payment-receipt');
    }
}
