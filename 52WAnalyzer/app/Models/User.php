<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

class User extends Authenticatable implements PasskeyUser
{
    use HasFactory, Notifiable, PasskeyAuthenticatable;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'role',
        'subscription_tier',
        'subscription_status',
        'billing_cycle',
        'trial_ends_at',
        'subscription_ends_at',
        'razorpay_customer_id',
        'credit_balance',
        'google_id',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'current_device_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'subscription_ends_at' => 'datetime',
            'password' => 'hashed',
            'credit_balance' => 'integer',
            'must_change_password' => 'boolean',
            'insights_scanned_on' => 'date',
            'display_preferences' => 'array',
        ];
    }

    /**
     * The user's display settings, with the default for anything they have not chosen.
     *
     * @return array<string, string>
     */
    public function displaySettings(): array
    {
        $saved = (array) ($this->display_preferences ?? []);
        $settings = [];
        foreach (config('display.settings') as $key => $setting) {
            $value = $saved[$key] ?? null;
            $settings[$key] = is_string($value) && array_key_exists($value, $setting['options']) ? $value : array_key_first($setting['options']);
        }

        return $settings;
    }

    /**
     * Stocks the user chose to keep scanned. Empty means "use the default": their largest holdings.
     */
    public function trackedStocks(): BelongsToMany
    {
        return $this->belongsToMany(Stock::class, 'tracked_stocks')->withTimestamps();
    }

    public function loginEvents(): HasMany
    {
        return $this->hasMany(LoginEvent::class)->latest('id');
    }

    public function brokerConnections(): HasMany
    {
        return $this->hasMany(BrokerConnection::class)->orderBy('provider')->orderBy('id');
    }

    public function creditTransactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class)->latest('id');
    }

    public function simulationRuns(): HasMany
    {
        return $this->hasMany(SimulationRun::class)->latest('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('created_at', 'desc');
    }

    public function watchlists(): HasMany
    {
        return $this->hasMany(Watchlist::class);
    }

    public function portfolios(): HasMany
    {
        return $this->hasMany(Portfolio::class);
    }

    public function portfolioAssetPrices(): HasMany
    {
        return $this->hasMany(PortfolioAssetPrice::class);
    }

    /**
     * Check if user is Super Admin.
     */
    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /**
     * Check if user has active Elite tier (or Admin).
     */
    public function isElite(): bool
    {
        if ($this->role === 'admin' || $this->role === 'elite' || $this->subscription_tier === 'ELITE') {
            return $this->hasActiveSubscription();
        }

        return false;
    }

    /**
     * Check if user has active Pro tier (or Elite/Admin).
     */
    public function isPro(): bool
    {
        if ($this->isElite()) {
            return true;
        }

        if ($this->role === 'pro' || $this->subscription_tier === 'PRO') {
            return $this->hasActiveSubscription();
        }

        // Active free trial gets full Pro features for 7 days
        if ($this->isTrialActive()) {
            return true;
        }

        return false;
    }

    /**
     * Check if user has active Starter tier (or Pro/Elite/Admin).
     */
    public function isStarter(): bool
    {
        if ($this->isPro()) {
            return true;
        }

        if ($this->role === 'starter' || $this->subscription_tier === 'STARTER') {
            return $this->hasActiveSubscription();
        }

        return false;
    }

    /**
     * Check if user's free trial is currently active.
     */
    public function isTrialActive(): bool
    {
        if ($this->role === 'free_trial' || $this->subscription_status === 'TRIALING') {
            return $this->trial_ends_at && $this->trial_ends_at->isFuture();
        }

        return false;
    }

    /**
     * Check if user subscription is active (or admin).
     */
    public function hasActiveSubscription(): bool
    {
        if ($this->role === 'admin') {
            return true;
        }
        if ($this->isTrialActive()) {
            return true;
        }

        if ($this->subscription_status === 'ACTIVE') {
            if (! $this->subscription_ends_at || $this->subscription_ends_at->isFuture()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check access to specific named feature facility.
     */
    public function canAccess(string $feature): bool
    {
        if ($this->role === 'admin') {
            return true;
        }

        return match ($feature) {
            // Basic Free features
            'risk_calculator_basic' => true,

            // Starter features (legacy checks; plans and prices live in config/plans.php)
            'momentum_dashboard', 'volume_gainers', 'date_matrix_7d', 're_emergence_5d', 'trade_journal_basic' => $this->isStarter(),

            // Pro features
            'date_matrix_full', 're_emergence_10d', 're_emergence_15d', 'trading_engine_candidates',
            'avoid_list', 'pattern_scanner', 'trade_journal_export' => $this->isPro(),

            // Elite features
            'strategy_simulation', 'batch_journal_ingestion', 'confluence_engine',
            'live_scraper_triggers', 'priority_support' => $this->isElite(),

            default => false,
        };
    }

    /**
     * Returns styled label and badge info for current tier.
     */
    public function getTierBadge(): array
    {
        if ($this->role === 'admin') {
            return ['name' => 'SUPER ADMIN', 'color' => 'red', 'icon' => '⚡', 'bg' => 'bg-rose-500/10 text-rose-600 dark:text-rose-400 border-rose-500/30'];
        }
        if ($this->isElite()) {
            return ['name' => strtoupper((string) config('plans.plans.ELITE.name')), 'color' => 'purple', 'icon' => '👑', 'bg' => 'bg-purple-500/10 text-purple-600 dark:text-purple-400 border-purple-500/30'];
        }
        if ($this->isPro()) {
            return ['name' => $this->isTrialActive() ? 'FREE TRIAL (7D)' : strtoupper((string) config('plans.plans.PRO.name')), 'color' => 'indigo', 'icon' => '⭐', 'bg' => 'bg-indigo-500/10 text-indigo-600 dark:text-indigo-400 border-indigo-500/30'];
        }
        if ($this->isStarter()) {
            return ['name' => strtoupper((string) config('plans.plans.STARTER.name')), 'color' => 'blue', 'icon' => '🚀', 'bg' => 'bg-blue-500/10 text-blue-600 dark:text-blue-400 border-blue-500/30'];
        }

        return ['name' => 'FREE GUEST', 'color' => 'slate', 'icon' => '👤', 'bg' => 'bg-slate-500/10 text-slate-600 dark:text-slate-400 border-slate-500/30'];
    }
}
