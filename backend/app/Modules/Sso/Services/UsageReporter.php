<?php

namespace App\Modules\Sso\Services;

use App\Models\Deck\Deck;
use App\Models\File;
use App\Modules\Sso\Models\PlanUsageEvent;
use App\Modules\Sso\Models\SsoIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Sends one day's usage of every BDREN-linked user to bdren.ai (POST {api_url}/usage/daily/), where the admin
 * panel's Usage page shows it per institution. Counts per task, named after the plan features:
 * ai_generations (finished AI generations), document_imports (documents added, deleted ones too),
 * decks (quizzes and quests created) and live_players (players who joined games the user hosted).
 *
 * bdren.ai replaces each member's day on every call, so sending a day again (every few minutes for today,
 * or a backfill) never double counts. Every linked user is sent, with no tasks when idle, so a day whose
 * counts went down is corrected too.
 */
class UsageReporter
{
    public const TASKS = [PlanLimits::AI_GENERATIONS, PlanLimits::DOCUMENT_IMPORTS, PlanLimits::DECKS, PlanLimits::LIVE_PLAYERS];

    /** bdren.ai takes at most 1000 members per call. */
    private const BATCH = 500;

    public function __construct(private SsoHttp $http) {}

    public function isConfigured(): bool
    {
        return (bool) config('sso.product_api_key') && (bool) config('sso.api_url');
    }

    /**
     * Reports `$day` (Y-m-d in sso.usage_timezone).
     *
     * @return array{members: int, unknown: int}
     */
    public function report(string $day): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('BDREN_PRODUCT_API_KEY or BDREN_API_URL is not set.');
        }
        $tz = config('sso.usage_timezone');
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $day, $tz);
        $end = $start->addDay();
        $counts = $this->countsBetween($start->utc(), $end->utc());
        $asOf = now()->toIso8601String();

        $sent = 0;
        $unknown = 0;
        SsoIdentity::query()->orderBy('id')->chunk(self::BATCH, function ($identities) use ($day, $counts, $asOf, &$sent, &$unknown) {
            $members = $identities->map(fn (SsoIdentity $identity) => [
                'issuer' => $identity->issuer,
                'zitadel_subject' => $identity->subject,
                'tasks' => $this->tasksOf($counts, $identity->user_id),
            ])->values()->all();

            [$request, $url] = $this->http->to(config('sso.api_url') . '/usage/daily/');
            $response = $request
                ->withHeaders(['X-Product-Api-Key' => config('sso.product_api_key')])
                ->post($url, ['day' => $day, 'as_of' => $asOf, 'members' => $members]);
            if (! $response->successful()) {
                throw new RuntimeException("bdren.ai refused the usage for {$day}: HTTP {$response->status()} " . mb_substr($response->body(), 0, 300));
            }
            $sent += count($members);
            $unknown += count($response->json('unknown_members') ?? []);
        });

        Log::info('sso.usage_reported', ['day' => $day, 'members' => $sent, 'unknown' => $unknown]);

        return ['members' => $sent, 'unknown' => $unknown];
    }

    /** @return array<string, array<int, int>> task => [user_id => count] for [start, end) */
    public function countsBetween(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return [
            PlanLimits::AI_GENERATIONS => PlanUsageEvent::query()
                ->where('feature', PlanLimits::AI_GENERATIONS)
                ->where('status', PlanUsageEvent::DONE)
                ->where('created_at', '>=', $start)->where('created_at', '<', $end)
                ->groupBy('user_id')->selectRaw('user_id AS k, SUM(quantity) AS n')->pluck('n', 'k')->map(fn ($n) => (int) $n)->all(),
            PlanLimits::DOCUMENT_IMPORTS => File::withTrashed()
                ->where('category', File::CATEGORY_DOCUMENT)
                ->where('created_at', '>=', $start)->where('created_at', '<', $end)
                ->groupBy('user_id')->selectRaw('user_id AS k, COUNT(*) AS n')->pluck('n', 'k')->map(fn ($n) => (int) $n)->all(),
            PlanLimits::DECKS => Deck::withTrashed()
                ->where('created_at', '>=', $start)->where('created_at', '<', $end)
                ->groupBy('owner_id')->selectRaw('owner_id AS k, COUNT(*) AS n')->pluck('n', 'k')->map(fn ($n) => (int) $n)->all(),
            PlanLimits::LIVE_PLAYERS => DB::table('deck_participants')
                ->join('deck_sessions', 'deck_sessions.id', '=', 'deck_participants.deck_session_id')
                ->where('deck_participants.created_at', '>=', $start)->where('deck_participants.created_at', '<', $end)
                ->groupBy('deck_sessions.host_user_id')
                ->selectRaw('deck_sessions.host_user_id AS k, COUNT(*) AS n')->pluck('n', 'k')->map(fn ($n) => (int) $n)->all(),
        ];
    }

    /** @param array<string, array<int, int>> $counts */
    private function tasksOf(array $counts, int $userId): array
    {
        $tasks = [];
        foreach (self::TASKS as $task) {
            $n = $counts[$task][$userId] ?? 0;
            if ($n > 0) {
                $tasks[] = ['task_type' => $task, 'credits' => $n, 'requests' => $n];
            }
        }

        return $tasks;
    }
}
