<?php

namespace App\Modules\Sso\Console;

use App\Modules\Sso\Services\UsageReporter;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Sends daily usage per BDREN-linked user to bdren.ai (its admin Usage page). Without --day it sends today and
 * yesterday (in sso.usage_timezone), so a day's last minutes are sent after midnight too. Run with --loop as a
 * long-lived process (the sso-usage-reporter service).
 */
class ReportUsage extends Command
{
    protected $signature = 'sso:report-usage
        {--day=* : Day(s) to send, YYYY-MM-DD (default: today and yesterday)}
        {--loop : Keep running}
        {--every=900 : With --loop, seconds between reports}
        {--max-runtime=3600 : With --loop, exit after this many seconds so the supervisor restarts a fresh process}';

    protected $description = 'Report Mindspear usage per BDREN member to bdren.ai';

    public function handle(UsageReporter $reporter): int
    {
        if (! $reporter->isConfigured()) {
            $this->warn('BDREN_PRODUCT_API_KEY is not set; nothing to report.');
            if ($this->option('loop')) {
                sleep(max(30, (int) $this->option('every')));
            }

            return self::SUCCESS;
        }

        $days = $this->option('day');
        foreach ($days as $day) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                $this->error("--day must look like 2026-12-07, not {$day}.");

                return self::INVALID;
            }
        }

        if (! $this->option('loop')) {
            foreach ($days ?: $this->recentDays() as $day) {
                $result = $reporter->report($day);
                $this->info("{$day}: sent {$result['members']} member(s), {$result['unknown']} unknown to bdren.ai.");
            }

            return self::SUCCESS;
        }

        $stopAt = time() + (int) $this->option('max-runtime');
        $every = max(60, (int) $this->option('every'));
        while (time() < $stopAt) {
            foreach ($this->recentDays() as $day) {
                try {
                    $reporter->report($day);
                } catch (Throwable $e) {
                    report($e);
                }
            }
            sleep(min($every, max(1, $stopAt - time())));
        }

        return self::SUCCESS;
    }

    /** @return list<string> today and yesterday */
    private function recentDays(): array
    {
        $today = CarbonImmutable::now(config('sso.usage_timezone'));

        return [$today->toDateString(), $today->subDay()->toDateString()];
    }
}
