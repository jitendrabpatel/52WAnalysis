<?php

namespace App\Http\Controllers;

use App\Models\SupportTicket;
use App\Services\Auth\Phone;
use App\Services\SupportDesk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Contact Us: complaints, data errors, suggestions, feedback and improvement ideas. Anyone can
 * write (email and mobile required) and follow a request with its reference and email address;
 * signed-in customers also see all their requests.
 */
class ContactController extends Controller
{
    private const ACCESS_KEY = 'support_access';

    public function create(Request $request): View
    {
        return view('contact.create', [
            'categories' => SupportTicket::CATEGORIES,
            'user' => $request->user(),
            'category' => array_key_exists((string) $request->query('category'), SupportTicket::CATEGORIES) ? $request->query('category') : null,
            'pageUrl' => $request->query('from'),
        ]);
    }

    public function store(Request $request, SupportDesk $desk): RedirectResponse
    {
        // Bots fill every field; people never see this one.
        if (filled($request->input('website'))) {
            return redirect()->route('contact.create');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'phone' => ['required', 'string', 'max:20'],
            'category' => ['required', Rule::in(array_keys(SupportTicket::CATEGORIES))],
            'subject' => ['required', 'string', 'min:5', 'max:200'],
            'message' => ['required', 'string', 'min:15', 'max:5000'],
            'page_url' => ['nullable', 'string', 'max:500'],
        ], ['message.min' => 'Please describe it in a little more detail (at least 15 characters).']);

        $data['phone'] = Phone::normalize($data['phone']) ?? throw ValidationException::withMessages(['phone' => 'Enter a valid mobile number, for example 98765 43210.']);
        $ticket = $desk->open($data, $request->user(), $request->ip());
        $this->grantAccess($request, $ticket);

        return redirect()->route('contact.show', $ticket)->with('status', "Thank you. Your request {$ticket->reference} is registered and a confirmation has been emailed to {$ticket->email}.");
    }

    public function track(Request $request): View
    {
        return view('contact.track', ['reference' => strtoupper((string) $request->query('reference', ''))]);
    }

    public function lookup(Request $request): RedirectResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:20'], 'email' => ['required', 'email', 'max:190']]);
        $ticket = SupportTicket::query()->where('reference', strtoupper(trim($data['reference'])))->where('email', strtolower(trim($data['email'])))->first();
        if ($ticket === null) {
            throw ValidationException::withMessages(['reference' => 'No request matches that reference and email address.']);
        }
        $this->grantAccess($request, $ticket);

        return redirect()->route('contact.show', $ticket);
    }

    public function show(Request $request, SupportTicket $ticket): View|RedirectResponse
    {
        if (! $this->mayView($request, $ticket)) {
            return redirect()->route('contact.track', ['reference' => $ticket->reference]);
        }

        return view('contact.show', ['ticket' => $ticket->load('publicMessages')]);
    }

    public function reply(Request $request, SupportTicket $ticket, SupportDesk $desk): RedirectResponse
    {
        abort_unless($this->mayView($request, $ticket), 403);
        abort_if($ticket->status === 'closed', 422, 'This request is closed. Please open a new one.');
        $data = $request->validate(['message' => ['required', 'string', 'min:2', 'max:5000']]);
        $desk->customerReply($ticket, $data['message'], $request->user());

        return redirect()->route('contact.show', $ticket)->with('status', 'Your message was added to the request.');
    }

    public function mine(Request $request): View
    {
        $user = $request->user();

        return view('contact.mine', [
            'tickets' => SupportTicket::query()
                ->where(fn ($query) => $query->where('user_id', $user->id)->orWhere('email', strtolower($user->email)))
                ->latest()
                ->paginate(20),
        ]);
    }

    private function mayView(Request $request, SupportTicket $ticket): bool
    {
        $user = $request->user();

        return ($user !== null && ($user->isAdmin() || $ticket->user_id === $user->id || strtolower($user->email) === $ticket->email))
            || in_array($ticket->reference, (array) $request->session()->get(self::ACCESS_KEY, []), true);
    }

    private function grantAccess(Request $request, SupportTicket $ticket): void
    {
        $references = (array) $request->session()->get(self::ACCESS_KEY, []);
        $request->session()->put(self::ACCESS_KEY, array_values(array_unique([...$references, $ticket->reference])));
    }
}
