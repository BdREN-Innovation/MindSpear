<?php

use App\Deck\Http\Controllers\Sessions\LiveSessionsController;
use Illuminate\Support\Facades\Route;

/*
| The host's live quiz and quest sessions across all decks (GET /api/v1/live-sessions), for the
| app-wide "live now" bar, the dashboard and the library badges. Sanctum; only the caller's own.
*/

Route::middleware(['auth:sanctum', 'throttle:deck-author'])
    ->get('live-sessions', [LiveSessionsController::class, 'index'])
    ->name('deck.live-sessions');
