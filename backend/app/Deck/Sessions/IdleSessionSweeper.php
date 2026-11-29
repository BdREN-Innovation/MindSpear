<?php

namespace App\Deck\Sessions;

use App\Deck\Exceptions\DeckException;
use App\Models\Deck\DeckSession;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ends live quiz and quest sessions nobody has touched for a while, so "Live now" always means live:
 * a host who closes the presenter tab otherwise leaves the session open forever.
 *
 * Activity is any change since the cutoff: the session itself, a slide run (the host moving on),
 * an answer, or a participant joining or leaving. Ending goes through SessionStateMachine::end, so
 * players are told, tokens are revoked and the results are kept, exactly as when the host ends it.
 */
class IdleSessionSweeper
{
    public function __construct(private readonly SessionStateMachine $machine) {}

    /** @return int how many sessions were ended */
    public function endIdleSince(CarbonInterface $cutoff): int
    {
        $idle = DeckSession::query()
            ->live()
            ->where('updated_at', '<', $cutoff)
            ->where(fn ($q) => $q->whereNull('started_at')->orWhere('started_at', '<', $cutoff))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('deck_session_slide_runs as r')
                ->whereColumn('r.deck_session_id', 'deck_sessions.id')->where('r.updated_at', '>=', $cutoff))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('deck_participants as p')
                ->whereColumn('p.deck_session_id', 'deck_sessions.id')->where('p.updated_at', '>=', $cutoff))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('deck_participant_answers as a')
                ->join('deck_participants as ap', 'ap.id', '=', 'a.deck_participant_id')
                ->whereColumn('ap.deck_session_id', 'deck_sessions.id')->where('a.updated_at', '>=', $cutoff))
            ->orderBy('id')
            ->limit(200)
            ->get();

        $ended = 0;
        foreach ($idle as $session) {
            try {
                $this->machine->end($session);
                $ended++;
                Log::info('deck.session.ended_idle', ['session_id' => $session->id, 'deck_id' => $session->deck_id]);
            } catch (DeckException) {
                // Ended meanwhile (by the host): nothing to do.
            }
        }

        return $ended;
    }
}
