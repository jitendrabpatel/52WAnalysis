<?php

namespace App\Models;

use Database\Factories\SupportTicketFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer request from the Contact Us page, tracked by its reference (IQ-2611-000123).
 */
class SupportTicket extends Model
{
    /** @use HasFactory<SupportTicketFactory> */
    use HasFactory;

    public const CATEGORIES = [
        'complaint' => 'Complaint',
        'data_error' => 'Data or AI output error',
        'suggestion' => 'Suggestion',
        'feedback' => 'Feedback',
        'improvement' => 'Improvement idea',
        'billing' => 'Billing or payment',
        'account' => 'Account or sign-in',
        'other' => 'Other',
    ];

    public const STATUSES = [
        'open' => 'Open',
        'in_progress' => 'In progress',
        'awaiting_customer' => 'Waiting for your reply',
        'resolved' => 'Resolved',
        'closed' => 'Closed',
    ];

    /** Requests that are handled first. */
    public const HIGH_PRIORITY = ['complaint', 'billing', 'data_error'];

    protected $fillable = ['reference', 'user_id', 'name', 'email', 'phone', 'category', 'subject', 'status', 'priority', 'page_url', 'ip_address', 'resolved_at'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportTicketMessage::class)->orderBy('id');
    }

    public function publicMessages(): HasMany
    {
        return $this->messages()->where('internal', false);
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst($this->category);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }

    public function isClosed(): bool
    {
        return in_array($this->status, ['resolved', 'closed'], true);
    }

    public function getRouteKeyName(): string
    {
        return 'reference';
    }
}
