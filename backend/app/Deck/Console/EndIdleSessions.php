<?php

namespace App\Deck\Console;

use App\Deck\Sessions\IdleSessionSweeper;
use Illuminate\Console\Command;
use Throwable;

/**
 * Ends live quiz and quest sessions with no activity for --hours (default 3). Run with --loop as a
 * long-lived process (the deck-idle-sweeper service), checking every --every seconds.
 */
class EndIdleSessions extends Command
{
    protected $signature = 'deck:end-idle-sessions
        {--hours=3 : End sessions with no activity for this many hours}
        {--loop : Keep running}
        {--every=600 : With --loop, seconds between checks}
        {--max-runtime=3600 : With --loop, exit after this many seconds so the supervisor restarts a fresh process}';

    protected $description = 'End live quiz and quest sessions nobody has used for a while';

    public function handle(IdleSessionSweeper $sweeper): int
    {
        $hours = max(1, (int) $this->option('hours'));
        if (! $this->option('loop')) {
            $this->info('Ended ' . $sweeper->endIdleSince(now()->subHours($hours)) . ' idle session(s).');

            return self::SUCCESS;
        }

        $stopAt = time() + (int) $this->option('max-runtime');
        $every = max(30, (int) $this->option('every'));
        while (time() < $stopAt) {
            try {
                $sweeper->endIdleSince(now()->subHours($hours));
            } catch (Throwable $e) {
                report($e);
            }
            sleep(min($every, max(1, $stopAt - time())));
        }

        return self::SUCCESS;
    }
}
