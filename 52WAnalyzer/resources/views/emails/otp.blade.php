<!DOCTYPE html>
<html lang="en">
<body style="margin:0;padding:24px;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <div style="max-width:480px;margin:0 auto;background:#ffffff;border-radius:16px;padding:28px;border:1px solid #e2e8f0;">
        <h1 style="font-size:18px;margin:0 0 8px;">{{ config('app.name') }}</h1>
        <p style="font-size:14px;line-height:1.5;margin:0 0 16px;">Use this code to {{ $purposeLabel }}:</p>
        <p style="font-size:32px;letter-spacing:8px;font-weight:700;margin:0 0 16px;text-align:center;font-family:monospace;">{{ $code }}</p>
        <p style="font-size:12px;line-height:1.5;color:#475569;margin:0;">
            It works for {{ $minutes }} minutes and only once. We will never ask you for it by phone, chat or email.
            If you did not ask for this code, you can ignore this message.
        </p>
    </div>
</body>
</html>
