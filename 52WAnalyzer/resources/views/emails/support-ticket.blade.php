<!DOCTYPE html>
<html lang="en">
<body style="margin:0;padding:24px;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:16px;padding:28px;border:1px solid #e2e8f0;">
        <h1 style="font-size:18px;margin:0 0 4px;">{{ config('app.name') }} support</h1>
        <p style="font-size:12px;color:#64748b;margin:0 0 16px;">Request {{ $ticket->reference }} · {{ $ticket->categoryLabel() }} · {{ $ticket->statusLabel() }}</p>

        @if($kind === 'received')
            <p style="font-size:14px;line-height:1.6;margin:0 0 12px;">Dear {{ $ticket->name }},</p>
            <p style="font-size:14px;line-height:1.6;margin:0 0 12px;">Thank you for writing to us. We have received your request <strong>“{{ $ticket->subject }}”</strong> and will reply within 2 working days{{ $ticket->priority === 'high' ? ' (complaints and billing issues are handled first)' : '' }}.</p>
            <p style="font-size:14px;line-height:1.6;margin:0 0 12px;">Your reference number is <strong style="font-family:monospace;">{{ $ticket->reference }}</strong>. Use it with your email address to follow your request:</p>
        @elseif($kind === 'alert')
            <p style="font-size:14px;line-height:1.6;margin:0 0 12px;"><strong>{{ $ticket->name }}</strong> ({{ $ticket->email }}, {{ $ticket->phone }}) {{ $body ? 'added to' : 'opened' }} a {{ $ticket->priority === 'high' ? 'HIGH PRIORITY ' : '' }}{{ strtolower($ticket->categoryLabel()) }} request:</p>
            <p style="font-size:14px;font-weight:bold;margin:0 0 8px;">{{ $ticket->subject }}</p>
            <div style="font-size:14px;line-height:1.6;white-space:pre-wrap;background:#f8fafc;border-radius:12px;padding:12px;margin:0 0 12px;">{{ $body ?? $ticket->messages()->value('body') }}</div>
        @else
            <p style="font-size:14px;line-height:1.6;margin:0 0 12px;">Dear {{ $ticket->name }},</p>
            <p style="font-size:14px;line-height:1.6;margin:0 0 12px;">There is an update on your request <strong>“{{ $ticket->subject }}”</strong>. Its status is now <strong>{{ $ticket->statusLabel() }}</strong>.</p>
            @if($body)
                <div style="font-size:14px;line-height:1.6;white-space:pre-wrap;background:#f8fafc;border-radius:12px;padding:12px;margin:0 0 12px;">{{ $body }}</div>
            @endif
        @endif

        <p style="margin:16px 0;">
            <a href="{{ $kind === 'alert' ? route('admin.support.show', $ticket) : route('contact.track', ['reference' => $ticket->reference]) }}" style="display:inline-block;background:#4f46e5;color:#ffffff;text-decoration:none;font-weight:bold;font-size:14px;padding:10px 18px;border-radius:10px;">{{ $kind === 'alert' ? 'Open on the support desk' : 'View your request' }}</a>
        </p>
        <p style="font-size:11px;line-height:1.5;color:#64748b;margin:0;">Please do not share passwords or one-time codes with anyone, including us. {{ config('app.name') }} provides information only and does not give investment advice.</p>
    </div>
</body>
</html>
