<?php

namespace App\Services;

use App\Mail\SupportTicketMail;
use App\Models\AppSetting;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Customer requests from the Contact Us page: opening them, replies, status changes and emails.
 * New requests are emailed to the addresses the admin sets on the support desk (app setting
 * "support.notification_emails"); customers are emailed on every reply or status change.
 */
class SupportDesk
{
    public const NOTIFY_SETTING = 'support.notification_emails';

    /**
     * @param  array{name: string, email: string, phone: string, category: string, subject: string, message: string, page_url?: string|null}  $data
     */
    public function open(array $data, ?User $user, ?string $ip): SupportTicket
    {
        $ticket = DB::transaction(function () use ($data, $user, $ip): SupportTicket {
            $ticket = SupportTicket::create([
                'reference' => 'TEMP-'.bin2hex(random_bytes(6)),
                'user_id' => $user?->id,
                'name' => $data['name'],
                'email' => strtolower($data['email']),
                'phone' => $data['phone'],
                'category' => $data['category'],
                'subject' => $data['subject'],
                'status' => 'open',
                'priority' => in_array($data['category'], SupportTicket::HIGH_PRIORITY, true) ? 'high' : 'normal',
                'page_url' => $data['page_url'] ?? null,
                'ip_address' => $ip,
            ]);
            // Readable, ordered reference: IQ-<yymm>-<6-digit id>.
            $ticket->update(['reference' => 'IQ-'.now()->format('ym').'-'.str_pad((string) $ticket->id, 6, '0', STR_PAD_LEFT)]);
            $ticket->messages()->create(['user_id' => $user?->id, 'author' => 'customer', 'body' => $data['message']]);

            return $ticket;
        });

        $this->send($ticket->email, new SupportTicketMail($ticket, 'received'));
        foreach ($this->notificationEmails() as $address) {
            $this->send($address, new SupportTicketMail($ticket, 'alert'));
        }

        return $ticket;
    }

    /**
     * A follow-up from the customer. Re-opens a ticket that was waiting for them.
     */
    public function customerReply(SupportTicket $ticket, string $body, ?User $user): void
    {
        $ticket->messages()->create(['user_id' => $user?->id, 'author' => 'customer', 'body' => $body]);
        if (in_array($ticket->status, ['awaiting_customer', 'resolved'], true)) {
            $ticket->update(['status' => 'open', 'resolved_at' => null]);
        } else {
            $ticket->touch();
        }
        foreach ($this->notificationEmails() as $address) {
            $this->send($address, new SupportTicketMail($ticket, 'alert', $body));
        }
    }

    /**
     * The support team's update: a reply to the customer, an internal note, and/or a new status.
     */
    public function staffUpdate(SupportTicket $ticket, User $staff, ?string $body, bool $internal, string $status): void
    {
        $previous = $ticket->status;
        if (filled($body)) {
            $ticket->messages()->create(['user_id' => $staff->id, 'author' => 'support', 'body' => $body, 'internal' => $internal]);
        }
        $ticket->update([
            'status' => $status,
            'resolved_at' => in_array($status, ['resolved', 'closed'], true) ? ($ticket->resolved_at ?? now()) : null,
        ]);

        // The customer hears about public replies and status changes, never internal notes.
        if ((filled($body) && ! $internal) || $previous !== $status) {
            $this->send($ticket->email, new SupportTicketMail($ticket, 'update', $internal ? null : $body));
        }
    }

    /**
     * @return array<int, string>
     */
    public function notificationEmails(): array
    {
        $valid = fn (array $emails): array => array_values(array_filter($emails, fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL)));

        // Addresses saved in Admin > Support Desk win; the .env list (SUPPORT_NOTIFICATION_EMAILS) is the default.
        return $valid((array) AppSetting::get(self::NOTIFY_SETTING, [])) ?: $valid((array) config('support.notification_emails', []));
    }

    /**
     * @param  array<int, string>  $emails
     */
    public function setNotificationEmails(array $emails): void
    {
        AppSetting::set(self::NOTIFY_SETTING, array_values(array_unique(array_map('strtolower', $emails))), 'Email addresses that receive new Contact Us requests');
    }

    private function send(string $address, SupportTicketMail $mail): void
    {
        try {
            Mail::to($address)->send($mail);
        } catch (Throwable $exception) {
            // A mail outage must not lose the request: it is saved and visible on the support desk.
            Log::warning('Support email could not be sent', ['to' => $address, 'ticket' => $mail->ticket->reference, 'error' => $exception->getMessage()]);
        }
    }
}
