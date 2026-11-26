<?php

namespace App\Services;

use App\Models\FeatureAccessSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Single source of truth for "can this user use this feature?".
 *
 * A feature's answer comes from, in order:
 *  1. admins: always yes;
 *  2. the feature's master switch (on hold = no for everyone else);
 *  3. an admin override for the user's category;
 *  4. the default level declared in config/features.php.
 */
class FeatureAccess
{
    /**
     * User categories an admin can switch features for.
     *
     * @var array<string, string>
     */
    public const CATEGORIES = [
        'guest' => 'Guest (signed out)',
        'free' => 'Registered, no plan',
        'trial' => 'Free trial',
        'starter' => 'Starter',
        'pro' => 'Pro',
        'elite' => 'Elite',
    ];

    /**
     * Categories granted by each default level.
     *
     * @var array<string, list<string>>
     */
    private const LEVELS = [
        'public' => ['guest', 'free', 'trial', 'starter', 'pro', 'elite'],
        'auth' => ['free', 'trial', 'starter', 'pro', 'elite'],
        'starter' => ['trial', 'starter', 'pro', 'elite'],
        'pro' => ['trial', 'pro', 'elite'],
        'elite' => ['elite'],
        'admin' => [],
    ];

    private const MASTER = '*';

    private const CACHE_KEY = 'feature-access.overrides';

    /** @var array<string, array<string, bool>>|null */
    private ?array $overrides = null;

    public function categoryFor(?User $user): string
    {
        return match (true) {
            $user === null => 'guest',
            $user->isTrialActive() => 'trial',
            $user->isElite() => 'elite',
            $user->isPro() => 'pro',
            $user->isStarter() => 'starter',
            default => 'free',
        };
    }

    public function allows(string $feature, ?User $user): bool
    {
        if ($user?->role === 'admin') {
            return true;
        }
        if (! $this->exists($feature) || $this->isOnHold($feature)) {
            return false;
        }

        return $this->categoryEnabled($feature, $this->categoryFor($user));
    }

    /**
     * Whether a nav link should be hidden: the feature is on hold, or an admin
     * explicitly switched it off for this user's category. Plain plan locks
     * stay visible so locked modules still advertise the upgrade.
     */
    public function isHiddenFor(string $feature, ?User $user): bool
    {
        if ($user?->role === 'admin' || ! $this->exists($feature)) {
            return false;
        }
        if ($this->isOnHold($feature)) {
            return true;
        }

        // No plan sells an admin-only feature, so there is nothing to advertise: keep it out of sight.
        if (config("features.catalog.{$feature}.default") === 'admin' && ! isset($this->loadOverrides()[$feature][$this->categoryFor($user)])) {
            return true;
        }

        return ($this->loadOverrides()[$feature][$this->categoryFor($user)] ?? null) === false;
    }

    public function isOnHold(string $feature): bool
    {
        return ($this->loadOverrides()[$feature][self::MASTER] ?? true) === false;
    }

    /**
     * The category's own setting, ignoring the master switch.
     */
    public function categoryEnabled(string $feature, string $category): bool
    {
        if ($category === 'guest' && $this->requiresLogin($feature)) {
            return false;
        }

        return $this->loadOverrides()[$feature][$category] ?? $this->defaultFor($feature, $category);
    }

    public function defaultFor(string $feature, string $category): bool
    {
        $level = config("features.catalog.{$feature}.default", 'admin');

        return in_array($category, self::LEVELS[$level] ?? [], true);
    }

    /**
     * Most pages assume a signed-in user, so signed-out access can only be
     * granted to features that explicitly allow it in the catalog.
     */
    public function requiresLogin(string $feature): bool
    {
        return (bool) config("features.catalog.{$feature}.requires_login", true);
    }

    public function isCustomised(string $feature): bool
    {
        return isset($this->loadOverrides()[$feature]);
    }

    /**
     * Plan to advertise when a user is locked out of a feature.
     */
    public function requiredTier(string $feature): string
    {
        $level = config("features.catalog.{$feature}.default", 'starter');

        return in_array($level, ['starter', 'pro', 'elite'], true) ? strtoupper($level) : 'STARTER';
    }

    /**
     * @return array<string, array{label: string, description: string, group: string, default: string}>
     */
    public function catalog(): array
    {
        return config('features.catalog');
    }

    public function exists(string $feature): bool
    {
        return array_key_exists($feature, $this->catalog());
    }

    /**
     * Save one feature's whole row of settings in one go. Values equal to the
     * default are not stored, so "customised" always means a real difference.
     *
     * @param  array<string, bool>  $categories  category => enabled
     */
    public function save(string $feature, bool $live, array $categories, ?User $actor = null): void
    {
        $this->assertFeature($feature);

        DB::transaction(function () use ($feature, $live, $categories, $actor): void {
            $desired = [self::MASTER => $live] + array_intersect_key($categories, self::CATEGORIES);
            if ($this->requiresLogin($feature)) {
                unset($desired['guest']);
            }

            foreach ($desired as $category => $enabled) {
                $isDefault = $category === self::MASTER ? $enabled === true : $enabled === $this->defaultFor($feature, $category);

                if ($isDefault) {
                    FeatureAccessSetting::query()->where(['feature' => $feature, 'category' => $category])->delete();

                    continue;
                }

                FeatureAccessSetting::query()->updateOrCreate(
                    ['feature' => $feature, 'category' => $category],
                    ['enabled' => $enabled, 'updated_by' => $actor?->id],
                );
            }
        });

        $this->flush();
    }

    public function reset(string $feature): void
    {
        $this->assertFeature($feature);
        FeatureAccessSetting::query()->where('feature', $feature)->delete();
        $this->flush();
    }

    public function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
        $this->overrides = null;
    }

    /**
     * @return array<string, array<string, bool>>
     */
    private function loadOverrides(): array
    {
        return $this->overrides ??= Cache::remember(self::CACHE_KEY, 3600, function (): array {
            $overrides = [];
            foreach (FeatureAccessSetting::query()->get(['feature', 'category', 'enabled']) as $row) {
                $overrides[$row->feature][$row->category] = (bool) $row->enabled;
            }

            return $overrides;
        });
    }

    private function assertFeature(string $feature): void
    {
        if (! $this->exists($feature)) {
            throw new InvalidArgumentException("Unknown feature [{$feature}].");
        }
    }
}
