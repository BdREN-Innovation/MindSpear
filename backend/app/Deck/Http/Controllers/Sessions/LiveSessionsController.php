<?php

namespace App\Deck\Http\Controllers\Sessions;

use App\Deck\Http\Controllers\DeckController;
use App\Models\Deck\DeckParticipant;
use App\Models\Deck\DeckSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in host's live quiz and quest sessions, across every deck, so the app can offer
 * "Return to live" wherever the host is (a closed presenter tab is otherwise a dead end).
 *
 *   GET /live-sessions → [{id, product, status, join_code, started_at, participant_count, deck: {id, title}}]
 *
 * participant_count counts the people still in the room (not left). Newest first.
 */
class LiveSessionsController extends DeckController
{
    private const LIMIT = 20;

    public function index(Request $request): JsonResponse
    {
        $sessions = DeckSession::query()
            ->live()
            ->where('host_user_id', $request->user()->id)
            ->with('deck:id,product,title')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();

        $ids = $sessions->pluck('id')->all();
        $present = $ids === [] ? collect() : DeckParticipant::query()->toBase()
            ->whereIn('deck_session_id', $ids)
            ->whereNull('left_at')
            ->groupBy('deck_session_id')
            ->selectRaw('deck_session_id, COUNT(*) AS n')
            ->pluck('n', 'deck_session_id');

        return $this->okResponse($sessions->map(fn (DeckSession $s) => [
            'id' => (int) $s->id,
            'product' => $s->deck->product,
            'status' => $s->status,
            'join_code' => $s->join_code,
            'started_at' => $s->started_at?->toISOString(),
            'participant_count' => (int) ($present[$s->id] ?? 0),
            'deck' => ['id' => (int) $s->deck->id, 'title' => $s->deck->title],
        ])->values()->all());
    }
}
