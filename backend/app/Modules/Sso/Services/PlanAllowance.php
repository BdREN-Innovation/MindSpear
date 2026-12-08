<?php

namespace App\Modules\Sso\Services;

use Carbon\CarbonImmutable;

/**
 * What one person's BDREN plan allows in Mindspear: the limits set per plan in
 * the bdren.ai admin panel (Configuration -> Packages), as
 * `{feature: {period: value}}`, and the window each period is counted over.
 * A feature without limits is unlimited. Periods: daily, weekly, monthly,
 * yearly, lifetime (a lifetime limit on decks, storage_mb or live_players is
 * a ceiling, not a counter).
 */
final class PlanAllowance
{
    /** bdren.ai's window names (allowance API `windows`) by period. */
    public const WINDOW_NAMES = ['daily' => 'day', 'weekly' => 'week', 'monthly' => 'month', 'yearly' => 'year', 'lifetime' => 'lifetime'];

    /**
     * @param  array<string, array<string, int>>  $limits  feature => period => value
     * @param  array<string, array{0: CarbonImmutable, 1: ?CarbonImmutable}>  $windows  period => [start, end (null: never)]
     */
    public function __construct(
        public readonly array $limits,
        public readonly array $windows,
        public readonly ?string $plan,
        public readonly string $upgradeUrl,
    ) {}

    /** From the bdren.ai allowance API body (POST /entitlements/allowance/). */
    public static function fromApi(array $body, string $fallbackUpgradeUrl): self
    {
        $windows = [];
        foreach (self::WINDOW_NAMES as $period => $name) {
            $window = $body['windows'][$name] ?? null;
            if (is_array($window) && is_string($window['start'] ?? null)) {
                $end = $window['end'] ?? null;
                $windows[$period] = [CarbonImmutable::parse($window['start']), is_string($end) ? CarbonImmutable::parse($end) : null];
            }
        }
        $url = $body['upgrade_url'] ?? null;

        return new self(
            self::cleanLimits($body['limits'] ?? []),
            $windows,
            is_string($body['package']['name'] ?? null) ? $body['package']['name'] : null,
            is_string($url) && $url !== '' ? $url : $fallbackUpgradeUrl,
        );
    }

    /** Free-plan limits with calendar windows in `$timezone` (bdren.ai's rule for Free: days, Monday weeks, months, years). */
    public static function calendar(array $limits, ?string $plan, string $upgradeUrl, string $timezone, ?CarbonImmutable $now = null): self
    {
        $local = ($now ?? CarbonImmutable::now())->setTimezone($timezone)->startOfDay();
        $windows = [];
        foreach (self::cleanLimits($limits) as $periods) {
            foreach (array_keys($periods) as $period) {
                $windows[$period] ??= match ($period) {
                    'daily' => [$local, $local->addDay()],
                    'weekly' => [$local->startOfWeek(CarbonImmutable::MONDAY), $local->startOfWeek(CarbonImmutable::MONDAY)->addWeek()],
                    'monthly' => [$local->startOfMonth(), $local->startOfMonth()->addMonthNoOverflow()],
                    'yearly' => [$local->startOfYear(), $local->startOfYear()->addYear()],
                    default => [CarbonImmutable::create(2020, 1, 1, 0, 0, 0, 'UTC'), null],
                };
            }
        }
        $windows = array_map(fn (array $w) => [$w[0]->utc(), $w[1]?->utc()], $windows);

        return new self(self::cleanLimits($limits), $windows, $plan, $upgradeUrl);
    }

    public function has(string $feature): bool
    {
        return ($this->limits[$feature] ?? []) !== [];
    }

    /** @return array<string, int> period => value */
    public function periods(string $feature): array
    {
        return $this->limits[$feature] ?? [];
    }

    /** The smallest of the feature's limits, or null when it has none (unlimited). */
    public function ceiling(string $feature): ?int
    {
        return $this->has($feature) ? min($this->periods($feature)) : null;
    }

    /** @return array{0: CarbonImmutable, 1: ?CarbonImmutable} [start, end (null: never)] of `$period` */
    public function window(string $period): array
    {
        return $this->windows[$period] ?? ($period === 'lifetime'
            ? [CarbonImmutable::create(2020, 1, 1, 0, 0, 0, 'UTC'), null]
            : [CarbonImmutable::now()->startOfDay(), CarbonImmutable::now()->startOfDay()->addDay()]);
    }

    /** Whether a window has ended since this was read (time to ask again). */
    public function stale(?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();
        foreach ($this->windows as [, $end]) {
            if ($end !== null && $end->lessThanOrEqualTo($now)) {
                return true;
            }
        }

        return false;
    }

    public function toArray(): array
    {
        return [
            'limits' => $this->limits,
            'windows' => array_map(fn (array $w) => [$w[0]->toIso8601String(), $w[1]?->toIso8601String()], $this->windows),
            'plan' => $this->plan,
            'upgrade_url' => $this->upgradeUrl,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self(
            $data['limits'] ?? [],
            array_map(fn (array $w) => [CarbonImmutable::parse($w[0]), $w[1] === null ? null : CarbonImmutable::parse($w[1])], $data['windows'] ?? []),
            $data['plan'] ?? null,
            (string) ($data['upgrade_url'] ?? ''),
        );
    }

    /** @return array<string, array<string, int>> whole, non-negative values under known periods only */
    private static function cleanLimits(mixed $limits): array
    {
        $out = [];
        foreach (is_array($limits) ? $limits : [] as $feature => $periods) {
            foreach (is_array($periods) ? $periods : [] as $period => $value) {
                if (isset(self::WINDOW_NAMES[$period]) && is_numeric($value) && (int) $value >= 0) {
                    $out[(string) $feature][$period] = (int) $value;
                }
            }
        }

        return $out;
    }
}
