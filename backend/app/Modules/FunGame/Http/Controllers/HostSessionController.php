<?php

namespace App\Modules\FunGame\Http\Controllers;

use App\Modules\FunGame\Http\Requests\StartSessionRequest;
use App\Modules\FunGame\Http\Resources\SessionPresenter;
use App\Modules\FunGame\Models\FunGameSession;
use App\Modules\FunGame\Services\SessionEngine;
use App\Modules\FunGame\Services\TimerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Deck\Results\Export\Sheet;
use App\Deck\Results\Export\SpreadsheetCell;
use App\Deck\Results\Export\Workbook;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HostSessionController extends FunGameController
{
    public function __construct(
        private readonly SessionEngine $engine,
        private readonly SessionPresenter $presenter,
        private readonly TimerService $timer,
    ) {}

    public function store(StartSessionRequest $request, int $game): JsonResponse
    {
        $model = $this->ownedGame($request, $game);
        $startsAt = $request->validated()['startsAt'] ?? null;
        $session = $this->engine->createSession($model, $startsAt ? Carbon::parse($startsAt) : null);

        return $this->createdResponse(['session' => $this->presenter->hostDetail($session->load('game'))], 'Lobby open.');
    }

    public function index(Request $request): JsonResponse
    {
        $statuses = array_filter(explode(',', (string) $request->query('status', '')));
        $sessions = FunGameSession::query()
            ->whereHas('game', fn ($q) => $q->where('user_id', $request->user()->id))
            ->when($statuses, fn ($q) => $q->whereIn('status', $statuses))
            ->with('game')
            ->withCount('participants')
            ->latest()
            ->limit(100)
            ->get();

        return $this->okResponse(['sessions' => $sessions->map(fn (FunGameSession $s) => [
            'id' => (string) $s->id,
            'quizId' => (string) $s->fun_game_id,
            'quizTitle' => $s->game->title,
            'status' => $s->status,
            'joinCode' => $s->join_code,
            'startsAt' => TimerService::iso($s->starts_at),
            'startedAt' => TimerService::iso($s->started_at),
            'finishedAt' => TimerService::iso($s->finished_at),
            'participantCount' => $s->participants_count,
            'timer' => $this->timer->config($s->game, $s->timer_snapshot),
        ])->all()]);
    }

    public function show(Request $request, int $session): JsonResponse
    {
        $model = $this->engine->sync($this->ownedSession($request, $session));

        return $this->okResponse(['session' => $this->presenter->hostDetail($model)]);
    }

    /**
     * A finished session's results to download: CSV (the leaderboard, default) or, with
     * ?format=xlsx, an Excel workbook with a Summary and the Leaderboard. 409 until it has finished.
     */
    public function export(Request $request, int $session): JsonResponse|StreamedResponse|BinaryFileResponse
    {
        $model = $this->ownedSession($request, $session)->loadMissing('game');
        if ($model->status !== FunGameSession::STATUS_FINISHED) {
            return response()->json(['success' => false, 'message' => 'Results can be downloaded once the game has finished.'], 409);
        }

        $players = $model->participants()->orderBy('rank')->orderBy('id')->get();
        $board = [['Rank', 'Name', 'Email', 'Score', 'Correct', 'Incorrect', 'Unanswered', 'Time (s)', 'Joined', 'Finished']];
        foreach ($players as $p) {
            $board[] = [
                $p->rank, $p->name, $p->email, round((float) $p->score, 2), (int) $p->correct_count, (int) $p->incorrect_count,
                (int) $p->unanswered_count, $p->elapsed_ms !== null ? round($p->elapsed_ms / 1000, 1) : null,
                self::when($p->joined_at), self::when($p->finished_at),
            ];
        }
        $base = Str::slug($model->game?->title ?: 'fun-game') . '-session-' . $model->id;

        if ($request->query('format') === 'xlsx') {
            $summary = [
                ['Game', $model->game?->title ?: 'Untitled'],
                ['Session', '#' . $model->id],
                ['Started', self::when($model->started_at)],
                ['Finished', self::when($model->finished_at)],
                ['Ended', $model->ended_by_host ? 'Ended early by the host' : 'Ran to the end'],
                ['Join code', $model->join_code],
                ['Players', $players->count()],
                ['Questions per player', $model->questionsPerPlayer()],
            ];

            return Excel::download(new Workbook([new Sheet('Summary', $summary, header: false), new Sheet('Leaderboard', $board)]), $base . '.xlsx');
        }

        return response()->streamDownload(function () use ($board) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($board as $row) {
                fputcsv($out, array_map(fn ($cell) => (string) SpreadsheetCell::safe($cell), $row));
            }
            fclose($out);
        }, $base . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private static function when(?\Carbon\CarbonInterface $at): string
    {
        return $at ? $at->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i') : '';
    }

    public function start(Request $request, int $session): JsonResponse
    {
        $model = $this->engine->start($this->ownedSession($request, $session));

        return $this->okResponse(['session' => $this->presenter->hostDetail($model)], 'Game started.');
    }

    public function end(Request $request, int $session): JsonResponse
    {
        $model = $this->engine->end($this->ownedSession($request, $session));

        return $this->okResponse(['session' => $this->presenter->hostDetail($model)], 'Game ended. Scoring now.');
    }

    public function leaderboard(Request $request, int $session): JsonResponse
    {
        $model = $this->engine->sync($this->ownedSession($request, $session));

        return $this->okResponse(['leaderboard' => $this->presenter->leaderboard($model, true)]);
    }

    public function participants(Request $request, int $session): JsonResponse
    {
        $model = $this->ownedSession($request, $session);

        return $this->okResponse(['participants' => $model->participants()->orderBy('joined_at')->get()
            ->map(fn ($p) => $this->presenter->participantSummary($p))->all()]);
    }
}
