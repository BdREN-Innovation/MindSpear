<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Quiz/QuizApiHelpers.php';

/*
 * GET /api/v1/live-sessions: the host's live quiz and quest sessions across all decks, for
 * "Return to live" anywhere in the app.
 */

uses(DatabaseTransactions::class);

beforeEach(function () {
    qapiSetUp();
});

it('lists only the caller\'s live sessions, newest first, with the people still in the room', function () {
    $host = qapiOwner();
    $algebra = qapiCreateQuiz($host, 'Algebra');
    $history = qapiCreateQuiz($host, 'History');

    $live = qapiStart($host, $algebra['id']);
    [$ada, $grace] = qapiJoin($live, ['Ada', 'Grace']);
    DB::table('deck_participants')->where('id', $grace['id'])->update(['left_at' => now()]);

    $ended = qapiStart($host, $history['id']);
    qapiAsHost($host);
    $this->postJson(QAPI_SESSIONS . "/{$ended['session_id']}/end")->assertOk();
    $newest = qapiStart($host, $history['id']);

    // Someone else's live session never shows.
    $other = qapiOwner();
    qapiStart($other, qapiCreateQuiz($other, 'Not yours')['id']);

    qapiAsHost($host);
    $data = $this->getJson('/api/v1/live-sessions')->assertOk()->json('data');

    expect(array_column($data, 'id'))->toBe([$newest['session_id'], $live['session_id']])
        ->and($data[1])->toMatchArray([
            'product' => 'quiz',
            'status' => 'live',
            'join_code' => $live['join_code'],
            'participant_count' => 1,
            'deck' => ['id' => $algebra['id'], 'title' => 'Algebra'],
        ])
        ->and($data[1]['started_at'])->not->toBeNull();
});

it('is empty when nothing is live, and needs a signed-in user', function () {
    $host = qapiOwner();
    qapiAsHost($host);
    $this->getJson('/api/v1/live-sessions')->assertOk()->assertJsonPath('data', []);

    app('auth')->forgetGuards();
    $this->getJson('/api/v1/live-sessions')->assertUnauthorized();
});

it('ends live sessions nobody has used for three hours, and keeps active ones', function () {
    $host = qapiOwner();
    $idle = qapiStart($host, qapiCreateQuiz($host, 'Forgotten')['id']);
    $busy = qapiStart($host, qapiCreateQuiz($host, 'Busy')['id']);

    $this->travel(4)->hours();
    // Someone joins the busy one now: that counts as activity.
    qapiJoin($busy, ['Late']);

    $this->artisan('deck:end-idle-sessions')->assertSuccessful();

    expect(\App\Models\Deck\DeckSession::find($idle['session_id'])->status)->toBe('ended')
        ->and(\App\Models\Deck\DeckSession::find($busy['session_id'])->status)->toBe('live');

    qapiAsHost($host);
    expect(array_column($this->getJson('/api/v1/live-sessions')->json('data'), 'id'))->toBe([$busy['session_id']]);
});

it('leaves a session started less than three hours ago alone, even without activity', function () {
    $host = qapiOwner();
    $fresh = qapiStart($host, qapiCreateQuiz($host, 'Just started')['id']);
    $this->travel(2)->hours();

    $this->artisan('deck:end-idle-sessions')->assertSuccessful();
    expect(\App\Models\Deck\DeckSession::find($fresh['session_id'])->status)->toBe('live');
});
