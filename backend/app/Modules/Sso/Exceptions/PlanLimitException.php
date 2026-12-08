<?php

namespace App\Modules\Sso\Exceptions;

/**
 * The person's BDREN plan doesn't allow this (429 `plan_limit_reached`). The
 * message says what ran out and when it comes back; `data` carries the
 * numbers and the upgrade link for the frontend.
 */
class PlanLimitException extends SsoException
{
    public const CODE = 'plan_limit_reached';

    public function __construct(
        string $message,
        public readonly string $feature,
        public readonly int $limit,
        public readonly int $used,
        public readonly ?string $period,
        public readonly ?string $resetsAt,
        public readonly string $upgradeUrl,
    ) {
        parent::__construct($message, 429, self::CODE, [
            'feature' => $feature,
            'limit' => $limit,
            'used' => $used,
            'period' => $period,
            'resets_at' => $resetsAt,
            'upgrade_url' => $upgradeUrl,
        ]);
    }
}
