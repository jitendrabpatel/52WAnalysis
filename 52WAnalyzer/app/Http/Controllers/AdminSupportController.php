<?php

namespace App\Http\Controllers;

use App\Models\SupportTicket;
use App\Services\SupportDesk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Support desk for the admin: every Contact Us request, replies, internal notes, statuses, and the
 * email addresses that receive new requests.
 */
class AdminSupportController extends Controller
{
    public function index(Request $request, SupportDesk $desk): View
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'all', ...array_keys(SupportTicket::STATUSES)])],
            'category' => ['nullable', Rule::in(array_keys(SupportTicket::CATEGORIES))],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $status = $validated['status'] ?? 'active';

        $tickets = SupportTicket::query()
            ->withCount('publicMessages')
            ->when($status === 'active', fn ($query) => $query->whereNotIn('status', ['resolved', 'closed']))
            ->when(! in_array($status, ['active', 'all'], true), fn ($query) => $query->where('status', $status))
            ->when($validated['category'] ?? null, fn ($query, $category) => $query->where('category', $category))
            ->when($validated['search'] ?? null, fn ($query, $search) => $query->where(fn ($match) => $match
                ->where('reference', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")->orWhere('subject', 'like', "%{$search}%")->orWhere('name', 'like', "%{$search}%")))
            ->orderByRaw("CASE WHEN priority = 'high' THEN 0 ELSE 1 END")
            ->latest('updated_at')
            ->paginate(25)
            ->withQueryString();

        return view('admin.support.index', [
            'tickets' => $tickets,
            'status' => $status,
            'category' => $validated['category'] ?? '',
            'search' => $validated['search'] ?? '',
            'counts' => SupportTicket::query()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status'),
            'notificationEmails' => $desk->notificationEmails(),
        ]);
    }

    public function show(SupportTicket $ticket): View
    {
        return view('admin.support.show', ['ticket' => $ticket->load(['messages', 'user'])]);
    }

    public function update(Request $request, SupportTicket $ticket, SupportDesk $desk): RedirectResponse
    {
        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:5000'],
            'internal' => ['nullable', 'boolean'],
            'status' => ['required', Rule::in(array_keys(SupportTicket::STATUSES))],
        ]);
        if (blank($data['message'] ?? null) && $data['status'] === $ticket->status) {
            throw ValidationException::withMessages(['message' => 'Write a reply or note, or change the status.']);
        }
        $desk->staffUpdate($ticket, $request->user(), $data['message'] ?? null, (bool) ($data['internal'] ?? false), $data['status']);

        return redirect()->route('admin.support.show', $ticket)->with('status', ($data['internal'] ?? false) ? 'Internal note saved.' : 'Saved. The customer has been emailed.');
    }

    public function settings(Request $request, SupportDesk $desk): RedirectResponse
    {
        $request->validate(['notification_emails' => ['nullable', 'string', 'max:1000']]);
        $emails = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) $request->input('notification_emails')) ?: [])));
        $invalid = array_filter($emails, fn ($email) => ! filter_var($email, FILTER_VALIDATE_EMAIL));
        if ($invalid !== []) {
            throw ValidationException::withMessages(['notification_emails' => 'Not a valid email address: '.implode(', ', $invalid)]);
        }
        $desk->setNotificationEmails($emails);

        return redirect()->route('admin.support.index')->with('status', $emails === [] ? 'No address set: new requests will only appear here.' : 'New requests will be emailed to '.implode(', ', $emails).'.');
    }
}
