<?php

namespace App\Http\Controllers;

use App\Exceptions\BrokerAuthException;
use App\Exceptions\BrokerException;
use App\Models\BrokerConnection;
use App\Services\Brokers\BrokerManager;
use App\Services\Brokers\BrokerPortfolioSync;
use App\Services\Brokers\BrokerProvider;
use App\Services\Brokers\BrokerSession;
use App\Services\Brokers\DirectLoginProvider;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class BrokerConnectionController extends Controller
{
    /**
     * Wizard step 1: choose a broker.
     */
    public function index(Request $request, BrokerManager $brokers): View
    {
        return view('brokers.index', [
            'providers' => $brokers->all(),
            'connections' => $request->user()->brokerConnections()->get(),
            'redirectUris' => collect(array_keys($brokers->all()))->mapWithKeys(fn (string $key): array => [$key => $brokers->redirectUri($key)])->all(),
        ]);
    }

    /**
     * Wizard step 2: explain what will happen and ask for explicit consent.
     */
    public function start(string $provider, BrokerManager $brokers): View|RedirectResponse
    {
        abort_unless($brokers->has($provider), 404);
        $broker = $brokers->provider($provider);

        if (! $broker->isConfigured()) {
            return redirect()->route('brokers.index')
                ->with('error', "{$broker->label()} is not available yet. Please try another broker or ask an administrator to enable it.");
        }

        return view('brokers.start', ['provider' => $broker, 'key' => $provider]);
    }

    /**
     * Wizard step 3: with consent given, hand the user to the broker's own login page.
     */
    public function authorizeLogin(Request $request, string $provider, BrokerManager $brokers): RedirectResponse
    {
        $request->validate(['consent' => ['accepted']], [
            'consent.accepted' => 'Please tick the box to confirm you allow us to read your holdings.',
        ]);

        return $this->beginLogin($request, $provider, $brokers, true);
    }

    /**
     * Direct login, used to reconnect an account that was already authorised once.
     */
    public function connect(Request $request, string $provider, BrokerManager $brokers): RedirectResponse
    {
        return $this->beginLogin($request, $provider, $brokers, false);
    }

    /**
     * Wizard step 5: show exactly what will be imported before anything is written.
     */
    public function review(Request $request, BrokerConnection $connection, BrokerPortfolioSync $sync, BrokerManager $brokers): View|RedirectResponse
    {
        $this->authorizeOwner($request, $connection);

        try {
            $preview = $sync->preview($connection);
        } catch (BrokerAuthException $exception) {
            return redirect()->route('brokers.start', $connection->provider)->with('warning', $exception->getMessage());
        } catch (BrokerException $exception) {
            return redirect()->route('brokers.index')->with('error', $exception->getMessage());
        }

        return view('brokers.review', [
            'connection' => $connection,
            'provider' => $brokers->provider($connection->provider),
            'preview' => $preview,
        ]);
    }

    private function beginLogin(Request $request, string $provider, BrokerManager $brokers, bool $consented): RedirectResponse
    {
        abort_unless($brokers->has($provider), 404);
        $broker = $brokers->provider($provider);

        if (! $broker->isConfigured()) {
            return redirect()->route('brokers.index')
                ->with('error', "{$broker->label()} is not set up on this platform yet. Please ask an administrator to add its API keys.");
        }

        $state = Str::random(40);
        $request->session()->put("broker_login.{$provider}", [
            'state' => $state,
            'user_id' => $request->user()->id,
            'expires_at' => now()->addMinutes((int) config('brokers.login_state_ttl_minutes', 10))->timestamp,
            'consented_at' => $consented ? now()->timestamp : null,
        ]);

        try {
            $loginUrl = $broker->authorizationUrl($state, $brokers->redirectUri($provider));
        } catch (BrokerException $exception) {
            $request->session()->forget("broker_login.{$provider}");

            return redirect()->route('brokers.index')->with('error', $exception->getMessage());
        }

        return redirect()->away($loginUrl);
    }

    /**
     * Step 2: the broker sends the user back with a one-time code. Verify the
     * state, trade the code for an access token (server to server) and sync.
     */
    public function callback(Request $request, string $provider, BrokerManager $brokers, BrokerPortfolioSync $sync): RedirectResponse
    {
        abort_unless($brokers->has($provider), 404);
        $broker = $brokers->provider($provider);

        $pending = $request->session()->pull("broker_login.{$provider}");
        $verified = is_array($pending)
            && (! $broker->usesStateParameter() || hash_equals((string) $pending['state'], (string) $request->query('state', '')))
            && $pending['user_id'] === $request->user()->id
            && $pending['expires_at'] >= now()->timestamp;

        if (! $verified) {
            return redirect()->route('portfolio.index')
                ->with('error', 'The broker login could not be verified or has timed out. Please start the connection again.');
        }

        if ($request->query->has('error')) {
            return redirect()->route('portfolio.index')
                ->with('error', "{$broker->label()} login was cancelled or denied.");
        }

        try {
            $session = $broker->completeLogin($request->query(), $brokers->redirectUri($provider));
        } catch (BrokerException $exception) {
            return redirect()->route('portfolio.index')->with('error', $exception->getMessage());
        }

        return $this->finishLogin($request, $provider, $broker, $session, $pending['consented_at'] ?? null, $sync);
    }

    /**
     * Administrators only: sign in to the platform owner's own account with the
     * credentials kept in .env. No redirect and no ngrok address are needed.
     */
    public function connectDirect(Request $request, string $provider, BrokerManager $brokers, BrokerPortfolioSync $sync): RedirectResponse
    {
        abort_unless($request->user()->isAdmin() && $brokers->has($provider), 404);
        $broker = $brokers->provider($provider);
        abort_unless($broker instanceof DirectLoginProvider && $broker->supportsDirectLogin(), 404);

        try {
            $session = $broker->directLogin();
        } catch (BrokerException $exception) {
            return redirect()->route('portfolio.index')->with('error', $exception->getMessage());
        }

        return $this->finishLogin($request, $provider, $broker, $session, now()->timestamp, $sync);
    }

    /**
     * Save the logged-in account, then send the user to review (first time) or sync straight away.
     */
    private function finishLogin(Request $request, string $provider, BrokerProvider $broker, BrokerSession $session, ?int $consentedAt, BrokerPortfolioSync $sync): RedirectResponse
    {
        $connection = BrokerConnection::query()->updateOrCreate(
            ['user_id' => $request->user()->id, 'provider' => $provider, 'broker_user_id' => $session->brokerUserId],
            [
                'broker_user_name' => $session->userName,
                'broker_email' => $session->email,
                'access_token' => $session->accessToken,
                'token_expires_at' => $session->expiresAt,
                'status' => BrokerConnection::STATUS_CONNECTED,
                'last_error' => null,
            ] + ($consentedAt ? ['consented_at' => Carbon::createFromTimestamp($consentedAt)] : []),
        );

        // First time for this account: let the client review what will be imported.
        // Daily reconnects of an account already in use refresh straight away.
        if ($connection->portfolio_id === null) {
            return redirect()->route('brokers.review', $connection)
                ->with('success', "Logged in to {$broker->label()}. Check your holdings below, then confirm the import.");
        }

        try {
            $result = $sync->sync($connection);
        } catch (BrokerException $exception) {
            return redirect()->route('portfolio.index')
                ->with('warning', "Connected to {$broker->label()}, but the first sync failed: {$exception->getMessage()}");
        }

        return redirect()->route('portfolio.index', ['portfolio' => $result['portfolio_id']])
            ->with('success', $this->syncMessage($broker->label(), $result, 'Connected to'));
    }

    public function sync(Request $request, BrokerConnection $connection, BrokerPortfolioSync $sync, BrokerManager $brokers): RedirectResponse
    {
        $this->authorizeOwner($request, $connection);

        try {
            $result = $sync->sync($connection);
        } catch (BrokerAuthException $exception) {
            return redirect()->route('portfolio.index')->with('warning', $exception->getMessage());
        } catch (BrokerException $exception) {
            return redirect()->route('portfolio.index')->with('error', $exception->getMessage());
        }

        return redirect()->route('portfolio.index', ['portfolio' => $result['portfolio_id']])
            ->with('success', $this->syncMessage($brokers->provider($connection->provider)->label(), $result, 'Synced'))
            ->with('broker_done', $brokers->provider($connection->provider)->label());
    }

    /**
     * Forget the connection: invalidate the token at the broker and delete it
     * here. The synced portfolio and its transactions stay with the user.
     */
    public function destroy(Request $request, BrokerConnection $connection, BrokerManager $brokers): RedirectResponse
    {
        $this->authorizeOwner($request, $connection);

        $brokers->provider($connection->provider)->revoke($connection->access_token);
        $connection->delete();

        return redirect()->route('portfolio.index')
            ->with('success', 'Broker disconnected and its access token removed. Your synced portfolio has been kept.');
    }

    private function authorizeOwner(Request $request, BrokerConnection $connection): void
    {
        abort_unless($connection->user_id === $request->user()->id, 404);
    }

    /**
     * @param  array{imported: int, skipped: list<string>, portfolio_id: int}  $result
     */
    private function syncMessage(string $label, array $result, string $verb): string
    {
        $message = "{$verb} {$label}: {$result['imported']} holdings imported.";
        if ($result['skipped'] !== []) {
            $shown = implode(', ', array_slice($result['skipped'], 0, 8));
            $more = count($result['skipped']) > 8 ? ' and more' : '';
            $message .= ' Skipped '.count($result['skipped'])." not found in the stock database: {$shown}{$more}.";
        }

        return $message;
    }
}
