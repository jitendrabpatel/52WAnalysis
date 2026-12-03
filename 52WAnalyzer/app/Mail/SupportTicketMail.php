<?php

namespace App\Mail;

use App\Models\SupportTicket;
use App\Services\SupportDesk;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Emails about a support request: 'received' (to the customer), 'alert' (to the support team) and
 * 'update' (to the customer, on a reply or status change).
 */
class SupportTicketMail extends Mailable
{
    public function __construct(public readonly SupportTicket $ticket, public readonly string $kind, public readonly ?string $body = null) {}

    public function envelope(): Envelope
    {
        $reference = $this->ticket->reference;

        // Replying to an alert goes to the customer; replying to a customer's email goes to the support inbox.
        $replyTo = $this->kind === 'alert'
            ? [new Address($this->ticket->email, $this->ticket->name)]
            : array_map(fn (string $email): Address => new Address($email), array_slice(app(SupportDesk::class)->notificationEmails(), 0, 1));

        return new Envelope(replyTo: $replyTo, subject: match ($this->kind) {
            'received' => "We received your request {$reference}",
            'alert' => ($this->ticket->priority === 'high' ? '[HIGH] ' : '')."New {$this->ticket->categoryLabel()} {$reference}: {$this->ticket->subject}",
            default => "Update on your request {$reference}: {$this->ticket->statusLabel()}",
        });
    }

    public function content(): Content
    {
        return new Content(view: 'emails.support-ticket');
    }
}
