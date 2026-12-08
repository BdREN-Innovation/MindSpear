<?php

namespace App\Modules\Sso\Services;

use App\Models\Deck\Deck;
use App\Models\File;
use App\Models\User;
use App\Modules\Sso\Exceptions\PlanLimitException;
use App\Modules\Sso\Exceptions\SsoException;
use App\Modules\Sso\Models\PlanUsageEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Holds people to their BDREN plan's Mindspear limits. The limits are set per
 * plan in the bdren.ai admin panel and read with PlanAllowanceClient; the
 * counting happens here, over the windows bdren.ai gives:
 *
 *   ai_generations    used up: one per AI run (plan_usage_events)
 *   document_imports  used up: one per document added to My Files
 *   decks             ceiling: quizzes and quests kept at once
 *   storage_mb        ceiling: My Files space (QuotaService)
 *   live_players      ceiling: players in one live game, from the host's plan
 *
 * A feature the plan doesn't limit is unlimited. While SSO_ENFORCE_ENTITLEMENTS
 * is false nothing is refused: what would have been is logged
 * (`plan_limits.would_refuse`) so limits can be tried before they bite.
 */
class PlanLimits
{
    public const AI_GENERATIONS = 'ai_generations';

    public const DOCUMENT_IMPORTS = 'document_imports';

    public const DECKS = 'decks';

    public const STORAGE_MB = 'storage_mb';

    public const LIVE_PLAYERS = 'live_players';

    public const FEATURES = [self::AI_GENERATIONS, self::DOCUMENT_IMPORTS, self::DECKS, self::STORAGE_MB, self::LIVE_PLAYERS];

    /** A generation still pending after this long stopped without saying so: it no longer counts. */
    public const PENDING_MINUTES = 10;

    /** Namespace for pg_advisory_xact_lock(namespace, user_id) (QuotaService uses 7301). */
    private const LOCK_NAMESPACE = 7310;

    /** Longest window first: when several are used up, the message names the one that lasts longest. */
    private const PERIOD_ORDER = ['lifetime', 'yearly', 'monthly', 'weekly', 'daily'];

    private const NOUNS = [
        self::AI_GENERATIONS => 'AI generations',
        self::DOCUMENT_IMPORTS => 'document uploads',
        self::DECKS => 'quizzes and quests',
        self::STORAGE_MB => 'MB of storage',
        self::LIVE_PLAYERS => 'players',
    ];

    private const WHEN = ['daily' => 'today', 'weekly' => 'this week', 'monthly' => 'this month', 'yearly' => 'this year'];

    public function __construct(private readonly PlanAllowanceClient $allowances) {}

    public function enforcing(): bool
    {
        return (bool) config('sso.enforce_entitlements');
    }

    /**
     * The person's plan; null when it isn't known (SSO off, or bdren.ai down with
     * nothing kept), which limits nothing unless SSO_ENTITLEMENTS_FAIL_OPEN=false.
     */
    public function allowance(User $user): ?PlanAllowance
    {
        $allowance = $this->allowances->for($user);
        if ($allowance === null && $this->allowances->isConfigured() && $this->enforcing() && ! config('sso.fail_open')) {
            throw new SsoException('Usage limits can\'t be checked right now. Please try again later.', 503, 'entitlements_unavailable');
        }

        return $allowance;
    }

    /** My Files space in bytes from the plan, or null when the plan sets none or limits aren't enforced (Mindspear's default applies). */
    public function storageBytes(User $user): ?int
    {
        if (! $this->enforcing()) {
            return null;
        }
        $mb = $this->allowance($user)?->ceiling(self::STORAGE_MB);

        return $mb === null ? null : $mb * 1024 * 1024;
    }

    /** Refuses a new quiz or quest past the plan's `decks` ceiling. */
    public function assertCanCreateDeck(User $owner): void
    {
        $allowance = $this->allowance($owner);
        $this->checkCeiling($owner, self::DECKS, $allowance, $this->decksOf($owner));
    }

    /** Refuses a new document in My Files past the plan's `document_imports`. */
    public function assertCanAddDocument(User $user): void
    {
        $this->checkUse($user, self::DOCUMENT_IMPORTS, 1, $this->allowance($user));
    }

    /**
     * Refuses (or logs, while not enforcing) when `$current` and `$adding` more
     * would pass the plan's ceiling on `$feature`. `$allowance` is read before
     * any transaction the caller holds, so no HTTP call runs under its locks.
     */
    public function checkCeiling(User $user, string $feature, ?PlanAllowance $allowance, int $current, int $adding = 1): void
    {
        $limit = $allowance?->ceiling($feature);
        if ($limit === null || $current + $adding <= $limit) {
            return;
        }
        $this->refuse($user, new PlanLimitException(
            $this->ceilingMessage($feature, $limit, $allowance), $feature, $limit, $current, null, null, $allowance->upgradeUrl,
        ));
    }

    /**
     * Starts one AI generation: refuses when the plan has none left, else records
     * it as pending (it counts from now). Call done() when it worked, cancel()
     * when it didn't. A per-person lock stops two runs both taking the last one.
     */
    public function begin(User $user, string $feature = self::AI_GENERATIONS, int $quantity = 1): PlanUsageEvent
    {
        $allowance = $this->allowance($user);

        return DB::transaction(function () use ($user, $feature, $quantity, $allowance) {
            DB::select('SELECT pg_advisory_xact_lock(?, ?)', [self::LOCK_NAMESPACE, $user->id]);
            $this->checkUse($user, $feature, $quantity, $allowance);

            return PlanUsageEvent::create(['token' => (string) Str::ulid(), 'user_id' => $user->id, 'feature' => $feature, 'quantity' => $quantity, 'status' => PlanUsageEvent::PENDING]);
        });
    }

    public function done(PlanUsageEvent $event): void
    {
        $event->forceFill(['status' => PlanUsageEvent::DONE])->save();
    }

    public function cancel(PlanUsageEvent $event): void
    {
        if ($event->status === PlanUsageEvent::PENDING) {
            $event->delete();
        }
    }

    /** Refuses (or logs) when `$quantity` more of `$feature` would pass any of the plan's limits on it. */
    public function checkUse(User $user, string $feature, int $quantity, ?PlanAllowance $allowance): void
    {
        foreach ($this->windowsOf($feature, $allowance) as $period => $limit) {
            [$start, $end] = $allowance->window($period);
            $used = $this->usedBetween($user, $feature, $start, $end);
            if ($used + $quantity > $limit) {
                $this->refuse($user, new PlanLimitException(
                    $this->useMessage($feature, $limit, $period, $end, $allowance), $feature, $limit, $used, $period,
                    $end?->toIso8601ZuluString(), $allowance->upgradeUrl,
                ));

                return;
            }
        }
    }

    /**
     * What the profile shows: per feature, the limit, use and reset of the window
     * with the least left (limit null: unlimited; used null: counted per game), and
     * every window under `windows` (longest first).
     *
     * @return list<array{feature: string, limit: ?int, used: ?int, remaining: ?int, reset_at: ?string, period: ?string, windows: list<array>}>
     */
    public function report(User $user, PlanAllowance $allowance): array
    {
        $rows = [];
        foreach (self::FEATURES as $feature) {
            $current = $this->currentOf($user, $feature);
            $row = ['feature' => $feature, 'limit' => null, 'used' => $current, 'remaining' => null, 'reset_at' => null, 'period' => null, 'windows' => []];
            foreach ($this->windowsOf($feature, $allowance) as $period => $limit) {
                [$start, $end] = $allowance->window($period);
                $used = $this->isCeiling($feature) ? $current : $this->usedBetween($user, $feature, $start, $end);
                $window = [
                    'period' => $period, 'limit' => $limit, 'used' => $used,
                    'remaining' => $used === null ? $limit : max(0, $limit - $used),
                    'reset_at' => $this->isCeiling($feature) ? null : $end?->toIso8601ZuluString(),
                ];
                $row['windows'][] = $window;
                if ($row['remaining'] === null || $window['remaining'] < $row['remaining']) {
                    $row = array_merge($row, $window);
                }
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** Uses of a used-up feature inside [$start, $end). */
    public function usedBetween(User $user, string $feature, CarbonImmutable $start, ?CarbonImmutable $end): int
    {
        if ($feature === self::DOCUMENT_IMPORTS) {
            // Deleted documents still count: reading them already happened.
            return File::withTrashed()
                ->where('user_id', $user->id)
                ->where('category', File::CATEGORY_DOCUMENT)
                ->where('created_at', '>=', $start)
                ->when($end, fn ($q) => $q->where('created_at', '<', $end))
                ->count();
        }

        return (int) PlanUsageEvent::query()
            ->where('user_id', $user->id)
            ->where('feature', $feature)
            ->where('created_at', '>=', $start)
            ->when($end, fn ($q) => $q->where('created_at', '<', $end))
            ->where(fn ($q) => $q->where('status', PlanUsageEvent::DONE)
                ->orWhere('created_at', '>', now()->subMinutes(self::PENDING_MINUTES)))
            ->sum('quantity');
    }

    private function decksOf(User $user): int
    {
        return Deck::query()->where('owner_id', $user->id)->count();
    }

    /** Where a ceiling stands now (null for live_players, which is per game). */
    private function currentOf(User $user, string $feature): ?int
    {
        return match ($feature) {
            self::DECKS => $this->decksOf($user),
            self::STORAGE_MB => (int) ceil(File::where('user_id', $user->id)->sum('size') / (1024 * 1024)),
            default => null,
        };
    }

    private function isCeiling(string $feature): bool
    {
        return in_array($feature, [self::DECKS, self::STORAGE_MB, self::LIVE_PLAYERS], true);
    }

    /** @return array<string, int> period => limit, longest window first */
    private function windowsOf(string $feature, ?PlanAllowance $allowance): array
    {
        $periods = $allowance?->periods($feature) ?? [];
        uksort($periods, fn ($a, $b) => array_search($a, self::PERIOD_ORDER, true) <=> array_search($b, self::PERIOD_ORDER, true));

        return $periods;
    }

    private function refuse(User $user, PlanLimitException $e): void
    {
        if ($this->enforcing()) {
            throw $e;
        }
        Log::info('plan_limits.would_refuse', [
            'user_id' => $user->id, 'feature' => $e->feature, 'limit' => $e->limit, 'used' => $e->used, 'period' => $e->period,
        ]);
    }

    private function useMessage(string $feature, int $limit, string $period, ?CarbonImmutable $end, PlanAllowance $allowance): string
    {
        $noun = self::NOUNS[$feature] ?? $feature;
        $plan = $this->planName($allowance);
        if ($limit === 0) {
            return "Your {$plan} doesn't include {$noun}. Upgrade your BDREN plan to use them.";
        }
        if ($period === 'lifetime' || $end === null) {
            return "You've used all {$limit} {$noun} included in your {$plan}. Upgrade your BDREN plan for more.";
        }
        $local = $end->setTimezone((string) config('sso.usage_timezone', 'Asia/Dhaka'));
        $more = $period === 'daily' ? 'More tomorrow' : 'More on ' . $local->format('j F');

        return "You've used all {$limit} {$noun} your {$plan} gives " . self::WHEN[$period] . ". {$more}, or upgrade your BDREN plan.";
    }

    private function ceilingMessage(string $feature, int $limit, PlanAllowance $allowance): string
    {
        $plan = $this->planName($allowance);

        return match ($feature) {
            self::DECKS => "Your {$plan} keeps up to {$limit} quizzes and quests. Delete one you no longer need, or upgrade your BDREN plan for more.",
            self::LIVE_PLAYERS => "This game is full: it can have {$limit} players at once.",
            default => "Your {$plan} allows {$limit} " . (self::NOUNS[$feature] ?? $feature) . '. Upgrade your BDREN plan for more.',
        };
    }

    private function planName(PlanAllowance $allowance): string
    {
        return $allowance->plan ? "{$allowance->plan} plan" : 'plan';
    }
}
