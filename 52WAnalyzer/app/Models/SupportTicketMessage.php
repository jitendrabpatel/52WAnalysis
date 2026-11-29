<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message on a support ticket: from the customer, a reply from the support team, or an
 * internal note the customer never sees.
 */
class SupportTicketMessage extends Model
{
    protected $fillable = ['support_ticket_id', 'user_id', 'author', 'body', 'internal'];

    protected function casts(): array
    {
        return ['internal' => 'boolean'];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }
}
