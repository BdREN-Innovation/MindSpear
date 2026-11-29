<?php

namespace App\Deck\Results;

use App\Deck\Http\Resources\SessionStatePresenter;
use App\Deck\Results\Export\Sheet;
use App\Deck\Results\Export\Workbook;
use App\Deck\Legacy\LegacyDeckImport;
use App\Deck\Legacy\LegacyResults;
use App\Deck\Slides\SlideTypeRegistry;
use App\Models\Deck\Deck;
use App\Models\Deck\DeckParticipant;
use App\Models\Deck\DeckParticipantAnswer;
use App\Models\Deck\DeckSession;
use App\Models\Deck\DeckSessionSlideRun;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * My Library > a quiz or quest > its sessions and their results (host only).
 *
 * - sessions(): every session the user hosted from a deck, newest first.
 * - results(): one session after the fact: each slide that takes answers and
 *   was reached, as the presenter saw it (participant view + final aggregate,
 *   SessionStatePresenter::presenterRun), plus every participant with their
 *   totals. Unlike the live leaderboard, people who closed their tab
 *   (left_at set) are still listed and ranked: they took part.
 * - csv(): the same participants, one column per slide with their answer.
 */
class SessionResultsService
{
    public function __construct(
        private readonly SlideTypeRegistry $registry,
        private readonly LegacyResults $legacy,
    ) {}

    /**
     * Sessions of the previous version's quiz / quest this deck was converted from
     * (LegacyDeckImport), grouped by source; opened through /legacy-results.
     *
     * @return list<array{source: string, id: int, title: string, sessions: list<array<string, mixed>>}>
     */
    public function legacySessions(Deck $deck, User $owner): array
    {
        $imports = LegacyDeckImport::query()
            ->where('deck_id', $deck->id)
            ->where('source_type', $deck->product)
            ->orderBy('source_id')
            ->get(['source_type', 'source_id']);

        $groups = [];
        foreach ($imports as $import) {
            $found = $this->legacy->show($owner, $import->source_type, (int) $import->source_id);
            if ($found !== null && $found['sessions'] !== []) {
                $groups[] = [
                    'source' => $found['source'],
                    'id' => $found['id'],
                    'title' => $found['title'],
                    'sessions' => $found['sessions'],
                ];
            }
        }

        return $groups;
    }

    /** @return list<array<string, mixed>> */
    public function sessions(Deck $deck, int $hostUserId): array
    {
        $sessions = DeckSession::query()
            ->where('deck_id', $deck->id)
            ->where('host_user_id', $hostUserId)
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        $ids = $sessions->pluck('id')->all();
        $participants = $ids === [] ? collect() : DeckParticipant::query()->toBase()
            ->whereIn('deck_session_id', $ids)
            ->groupBy('deck_session_id')
            ->selectRaw('deck_session_id, COUNT(*) AS n')
            ->pluck('n', 'deck_session_id');
        $answers = $ids === [] ? collect() : DB::table('deck_participant_answers as a')
            ->join('deck_participants as p', 'p.id', '=', 'a.deck_participant_id')
            ->whereIn('p.deck_session_id', $ids)
            ->groupBy('p.deck_session_id')
            ->selectRaw('p.deck_session_id, COUNT(*) AS n')
            ->pluck('n', 'deck_session_id');

        return $sessions->map(fn (DeckSession $s) => [
            'id' => (int) $s->id,
            'status' => $s->status,
            'join_code' => $s->join_code,
            'created_at' => $s->created_at?->toISOString(),
            'started_at' => $s->started_at?->toISOString(),
            'ended_at' => $s->ended_at?->toISOString(),
            'participant_count' => (int) ($participants[$s->id] ?? 0),
            'answer_count' => (int) ($answers[$s->id] ?? 0),
        ])->values()->all();
    }

    public function results(DeckSession $session): array
    {
        $session->loadMissing('deck');
        $runs = $this->answerRuns($session);
        $scored = $session->deck?->product === Deck::PRODUCT_QUIZ;

        return [
            'session' => [
                'id' => (int) $session->id,
                'deck_id' => (int) $session->deck_id,
                'product' => $session->deck?->product,
                'deck_title' => $session->deck?->title,
                'theme' => SessionStatePresenter::theme($session),
                'status' => $session->status,
                'join_code' => $session->join_code,
                'started_at' => $session->started_at?->toISOString(),
                'ended_at' => $session->ended_at?->toISOString(),
            ],
            'scored' => $scored,
            'runs' => $runs->map(fn (DeckSessionSlideRun $run) => SessionStatePresenter::presenterRun($run))->values()->all(),
            'participants' => $this->participants($session, $runs),
            'server_time' => now()->toISOString(),
        ];
    }

    /** @return iterable<list<string|int|null>> rows, header first */
    public function csv(DeckSession $session): iterable
    {
        $runs = $this->answerRuns($session);
        $participants = $this->participants($session, $runs);
        $scored = $session->deck?->product === Deck::PRODUCT_QUIZ;

        $header = $scored ? ['Rank', 'Name', 'Points', 'Correct', 'Answered', 'Joined'] : ['Name', 'Answered', 'Joined'];
        foreach ($runs->values() as $i => $run) {
            $title = trim((string) $run->title_snapshot);
            $header[] = 'Q' . ($i + 1) . ($title !== '' ? ': ' . mb_substr($title, 0, 80) : '');
        }
        yield $header;

        $answers = DeckParticipantAnswer::query()
            ->whereIn('slide_run_id', $runs->pluck('id'))
            ->get(['deck_participant_id', 'slide_run_id', 'answer_payload', 'is_correct'])
            ->groupBy('deck_participant_id');

        foreach ($participants as $p) {
            $row = $scored
                ? [$p['rank'], $p['display_name'], $p['total_points'], $p['correct'], $p['answered'], $p['joined_at']]
                : [$p['display_name'], $p['answered'], $p['joined_at']];
            $mine = ($answers[$p['participant_id']] ?? collect())->keyBy('slide_run_id');
            foreach ($runs as $run) {
                $answer = $mine[$run->id] ?? null;
                if (! $answer) {
                    $row[] = '';

                    continue;
                }
                $text = AnswerText::format($answer->answer_payload ?? [], $run->options_snapshot ?? []);
                $mark = $answer->is_correct === null ? '' : ($answer->is_correct ? ' ✓' : ' ✗');
                $row[] = $text . $mark;
            }
            yield $row;
        }
    }

    /**
     * One session as an Excel workbook: Summary, Leaderboard (quiz) or Participants (quest),
     * Answers (as the CSV) and Question stats (responses, correct share, most given answers).
     */
    public function workbook(DeckSession $session): Workbook
    {
        $report = $this->report($session);

        return new Workbook([
            new Sheet('Summary', $report['summary'], header: false),
            new Sheet($report['people']['title'], $report['people']['rows']),
            new Sheet('Answers', iterator_to_array($this->csv($session), false)),
            new Sheet('Question stats', $report['stats']),
        ]);
    }

    /**
     * The tables behind the Excel workbook and the printable report, so both show the same numbers:
     * summary (label, value pairs), people (title + rows, header first) and question stats (header first).
     *
     * @return array{title: string, product: ?string, summary: list<array{0:string,1:mixed}>, people: array{title:string, rows: list<list<mixed>>}, stats: list<list<mixed>>}
     */
    public function report(DeckSession $session): array
    {
        $session->loadMissing('deck');
        $runs = $this->answerRuns($session);
        $participants = $this->participants($session, $runs);
        $scored = $session->deck?->product === Deck::PRODUCT_QUIZ;
        $answers = DeckParticipantAnswer::query()
            ->whereIn('slide_run_id', $runs->pluck('id'))
            ->get(['deck_participant_id', 'slide_run_id', 'answer_payload', 'is_correct']);

        $noun = $scored ? 'Quiz' : 'Quest';
        $summary = [
            [$noun, $session->deck?->title ?: 'Untitled'],
            ['Session', '#' . $session->id],
            ['Status', $session->status === DeckSession::STATUS_LIVE ? 'Live (still running)' : 'Ended'],
            ['Started', self::when($session->started_at)],
            ['Ended', $session->ended_at ? self::when($session->ended_at) : '—'],
            ['Duration', self::duration($session->started_at, $session->ended_at)],
            ['Join code', $session->join_code],
            ['Participants', count($participants)],
            ['Questions', $runs->count()],
            ['Answers', $answers->count()],
        ];
        if ($scored && $participants !== []) {
            $summary[] = ['Average points', round(array_sum(array_column($participants, 'total_points')) / count($participants), 1)];
            $scoredAnswers = $answers->whereNotNull('is_correct');
            if ($scoredAnswers->isNotEmpty()) {
                $summary[] = ['Correct answers', round(100 * $scoredAnswers->where('is_correct', true)->count() / $scoredAnswers->count()) . '%'];
            }
        }

        $people = $scored
            ? [['Rank', 'Name', 'Points', 'Correct', 'Answered', 'Joined', 'Left early']]
            : [['Name', 'Answered', 'Joined', 'Left early']];
        foreach ($participants as $p) {
            $joined = $p['joined_at'] ? self::when(\Illuminate\Support\Carbon::parse($p['joined_at'])) : '';
            $people[] = $scored
                ? [$p['rank'] ?? null, $p['display_name'] ?: 'Anonymous', $p['total_points'], $p['correct'], $p['answered'], $joined, $p['left'] ? 'Yes' : '']
                : [$p['display_name'] ?: 'Anonymous', $p['answered'], $joined, $p['left'] ? 'Yes' : ''];
        }

        $stats = [$scored
            ? ['#', 'Question', 'Type', 'Responses', 'Correct', '% correct', 'Most given answers']
            : ['#', 'Question', 'Type', 'Responses', 'Most given answers']];
        $byRun = $answers->groupBy('slide_run_id');
        foreach ($runs->values() as $i => $run) {
            $given = $byRun[$run->id] ?? collect();
            $top = $given
                ->map(fn ($a) => AnswerText::format($a->answer_payload ?? [], $run->options_snapshot ?? []))
                ->filter(fn ($text) => $text !== '')
                ->countBy()
                ->sortDesc()
                ->take(5)
                ->map(fn ($n, $text) => mb_substr((string) $text, 0, 60) . " ({$n})")
                ->implode(' · ');
            $row = [$i + 1, trim((string) $run->title_snapshot) ?: 'Untitled', str_replace('_', ' ', (string) $run->type_snapshot), $given->count()];
            if ($scored) {
                $marked = $given->whereNotNull('is_correct');
                $correct = $marked->where('is_correct', true)->count();
                $row[] = $marked->isEmpty() ? '—' : $correct;
                $row[] = $marked->isEmpty() ? '—' : round(100 * $correct / $marked->count()) . '%';
            }
            $row[] = $top;
            $stats[] = $row;
        }

        return [
            'title' => $session->deck?->title ?: 'Untitled',
            'product' => $session->deck?->product,
            'summary' => $summary,
            'people' => ['title' => $scored ? 'Leaderboard' : 'Participants', 'rows' => $people],
            'stats' => $stats,
        ];
    }

    /** Every session of a deck the host ran, as one workbook: an overview and every leaderboard. */
    public function deckWorkbook(Deck $deck, int $hostUserId): Workbook
    {
        $sessions = DeckSession::query()
            ->where('deck_id', $deck->id)
            ->where('host_user_id', $hostUserId)
            ->orderByDesc('id')
            ->limit(200)
            ->get();
        $scored = $deck->product === Deck::PRODUCT_QUIZ;

        $overview = [['Session', 'Started', 'Status', 'Duration', 'Join code', 'Participants', 'Questions', 'Answers']];
        $boards = [$scored
            ? ['Session', 'Started', 'Rank', 'Name', 'Points', 'Correct', 'Answered']
            : ['Session', 'Started', 'Name', 'Answered']];
        foreach ($sessions as $session) {
            $session->setRelation('deck', $deck);
            $runs = $this->answerRuns($session);
            $participants = $this->participants($session, $runs);
            $started = self::when($session->started_at);
            $overview[] = [
                '#' . $session->id, $started,
                $session->status === DeckSession::STATUS_LIVE ? 'Live' : 'Ended',
                self::duration($session->started_at, $session->ended_at),
                $session->join_code, count($participants), $runs->count(),
                array_sum(array_column($participants, 'answered')),
            ];
            foreach ($participants as $p) {
                $boards[] = $scored
                    ? ['#' . $session->id, $started, $p['rank'] ?? null, $p['display_name'] ?: 'Anonymous', $p['total_points'], $p['correct'], $p['answered']]
                    : ['#' . $session->id, $started, $p['display_name'] ?: 'Anonymous', $p['answered']];
            }
        }

        return new Workbook([
            new Sheet('Sessions', $overview),
            new Sheet($scored ? 'Leaderboards' : 'Participants', $boards),
        ]);
    }

    private static function when(?CarbonInterface $at): string
    {
        return $at ? $at->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i') : '';
    }

    private static function duration(?CarbonInterface $start, ?CarbonInterface $end): string
    {
        if (! $start) {
            return '';
        }
        $minutes = (int) floor($start->diffInMinutes($end ?? now(), true));

        return sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60) . ($end ? '' : ' (still live)');
    }

    /** Runs that take answers and were reached (left `waiting`), in slide order. */
    private function answerRuns(DeckSession $session): Collection
    {
        return $session->runs()
            ->where('state', '!=', DeckSessionSlideRun::STATE_WAITING)
            ->get()
            ->filter(function (DeckSessionSlideRun $run) {
                $type = (string) $run->type_snapshot;

                return $this->registry->has($type) && $this->registry->for($type)->acceptsAnswers();
            })
            ->each(fn (DeckSessionSlideRun $run) => $run->setRelation('session', $session))
            ->values();
    }

    /**
     * Everyone who joined, best first: points (quiz), then answered, then join time.
     * Ties on points share a rank (1, 2, 2, 4), as on the live leaderboard.
     *
     * @return list<array{rank:?int, participant_id:int, display_name:?string, emoji_avatar:?string, total_points:int, answered:int, correct:int, joined_at:?string, left:bool}>
     */
    private function participants(DeckSession $session, Collection $runs): array
    {
        $counts = DeckParticipantAnswer::query()->toBase()
            ->whereIn('slide_run_id', $runs->pluck('id'))
            ->groupBy('deck_participant_id')
            ->selectRaw('deck_participant_id, COUNT(*) AS answered, COUNT(*) FILTER (WHERE is_correct) AS correct')
            ->get()
            ->keyBy('deck_participant_id');

        $rows = DeckParticipant::query()
            ->where('deck_session_id', $session->id)
            ->get(['id', 'display_name', 'emoji_avatar', 'total_points', 'joined_at', 'created_at', 'left_at'])
            ->map(fn (DeckParticipant $p) => [
                'participant_id' => (int) $p->id,
                'display_name' => $p->display_name,
                'emoji_avatar' => $p->emoji_avatar,
                'total_points' => (int) ($p->total_points ?? 0),
                'answered' => (int) ($counts[$p->id]->answered ?? 0),
                'correct' => (int) ($counts[$p->id]->correct ?? 0),
                'joined_at' => ($p->joined_at ?? $p->created_at)?->toISOString(),
                'left' => $p->left_at !== null,
            ])
            ->sort(fn ($a, $b) => [$b['total_points'], $b['answered'], $a['joined_at'] ?? '', $a['participant_id']]
                <=> [$a['total_points'], $a['answered'], $b['joined_at'] ?? '', $b['participant_id']])
            ->values();

        $rank = 0;
        $previous = null;

        return $rows->map(function (array $row, int $index) use (&$rank, &$previous) {
            if ($row['total_points'] !== $previous) {
                $rank = $index + 1;
                $previous = $row['total_points'];
            }

            return ['rank' => $rank] + $row;
        })->all();
    }
}
