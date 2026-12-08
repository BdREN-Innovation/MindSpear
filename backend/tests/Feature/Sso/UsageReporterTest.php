<?php

use App\Models\Deck\Deck;
use App\Models\Deck\DeckParticipant;
use App\Models\Deck\DeckSession;
use App\Models\File;
use App\Models\User;
use App\Modules\Sso\Models\PlanUsageEvent;
use App\Modules\Sso\Models\SsoIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

/*
 * sso:report-usage: one day's counts per BDREN-linked user, sent to bdren.ai's admin Usage page.
 */

uses(DatabaseTransactions::class);

const UR_API = 'https://api.usage.test/api/v1';

beforeEach(function () {
    Event::fake();
    config([
        'sso.issuer' => 'https://auth.usage.test',
        'sso.connect_url' => null,
        'sso.api_url' => UR_API,
        'sso.product_api_key' => 'product-key',
        'sso.usage_timezone' => 'Asia/Dhaka',
    ]);
    $this->sent = [];
    $this->refuse = false;
    Http::fake(function (HttpRequest $request) {
        if ($this->refuse) {
            return Http::response(['error' => 'invalid'], 400);
        }
        $this->sent[] = $request;

        return Http::response(['day' => $request['day'], 'unknown_members' => []]);
    });
});

function urUser(bool $linked = true): User
{
    $user = User::create([
        'first_name' => 'Usage', 'last_name' => 'User', 'email' => 'usage-' . str()->uuid() . '@example.test',
        'email_verified_at' => now(), 'is_verified' => true, 'password' => Hash::make('password'),
    ]);
    if ($linked) {
        SsoIdentity::create([
            'user_id' => $user->id, 'issuer' => 'https://auth.usage.test', 'subject' => 'sub-' . $user->id,
            'email' => $user->email, 'email_verified' => true, 'linked_via' => SsoIdentity::VIA_SUBJECT,
        ]);
    }

    return $user;
}

function urDocument(User $owner): File
{
    return File::create([
        'name' => 'notes.pdf', 'type' => 'document', 'category' => File::CATEGORY_DOCUMENT, 'visibility' => File::VISIBILITY_PUBLIC,
        'path' => 'storage/library/' . $owner->id . '/documents/notes.pdf', 'mime_type' => 'application/pdf', 'extension' => 'pdf',
        'size' => 10, 'user_id' => $owner->id,
    ]);
}

function urMember(array $body, User $user): ?array
{
    return collect($body['members'])->firstWhere('zitadel_subject', 'sub-' . $user->id);
}

it('sends each linked user\'s counts for a Dhaka day, idle users with no tasks', function () {
    // 2026-12-07 in Dhaka is 2026-12-06 18:00 to 2026-12-07 18:00 UTC.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00', 'UTC'));
    $host = urUser();
    $idle = urUser();
    $unlinked = urUser(false);

    PlanUsageEvent::create(['token' => str()->ulid(), 'user_id' => $host->id, 'feature' => 'ai_generations', 'quantity' => 1, 'status' => PlanUsageEvent::DONE]);
    PlanUsageEvent::create(['token' => str()->ulid(), 'user_id' => $host->id, 'feature' => 'ai_generations', 'quantity' => 1, 'status' => PlanUsageEvent::DONE]);
    PlanUsageEvent::create(['token' => str()->ulid(), 'user_id' => $host->id, 'feature' => 'ai_generations', 'quantity' => 1, 'status' => PlanUsageEvent::PENDING]);
    urDocument($host)->delete(); // deleted documents still count
    $deck = Deck::factory()->ownedBy($host)->create();
    Deck::factory()->ownedBy($unlinked)->create();
    $session = DeckSession::factory()->create(['deck_id' => $deck->id, 'host_user_id' => $host->id]);
    DeckParticipant::factory()->count(3)->create(['deck_session_id' => $session->id]);

    // Yesterday in Dhaka (before 18:00 UTC on the 6th): not part of the 7th.
    $this->travelTo(CarbonImmutable::parse('2026-12-06 17:59', 'UTC'));
    PlanUsageEvent::create(['token' => str()->ulid(), 'user_id' => $host->id, 'feature' => 'ai_generations', 'quantity' => 1, 'status' => PlanUsageEvent::DONE]);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00', 'UTC'));

    $this->artisan('sso:report-usage', ['--day' => ['2026-12-07']])->assertSuccessful();

    expect($this->sent)->toHaveCount(1);
    $request = $this->sent[0];
    expect($request->url())->toBe(UR_API . '/usage/daily/')
        ->and($request->header('X-Product-Api-Key')[0])->toBe('product-key')
        ->and($request['day'])->toBe('2026-12-07');
    $tasks = collect(urMember($request->data(), $host)['tasks'])->keyBy('task_type');
    expect($tasks['ai_generations'])->toMatchArray(['credits' => 2, 'requests' => 2])
        ->and($tasks['document_imports']['requests'])->toBe(1)
        ->and($tasks['decks']['requests'])->toBe(1)
        ->and($tasks['live_players']['requests'])->toBe(3)
        ->and(urMember($request->data(), $idle)['tasks'])->toBe([])
        ->and(urMember($request->data(), $unlinked))->toBeNull();
});

it('sends today and yesterday by default, and refuses a malformed day', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07 19:00', 'UTC')); // already the 8th in Dhaka
    urUser();

    $this->artisan('sso:report-usage')->assertSuccessful();
    expect(collect($this->sent)->map(fn ($r) => $r['day'])->all())->toBe(['2026-12-08', '2026-12-07']);

    $this->artisan('sso:report-usage', ['--day' => ['7 Dec']])->assertFailed();
});

it('does nothing without a product key', function () {
    config(['sso.product_api_key' => null]);
    urUser();

    $this->artisan('sso:report-usage')->assertSuccessful();
    expect($this->sent)->toBe([]);
});

it('fails loudly when bdren.ai refuses the report', function () {
    $this->refuse = true;
    urUser();

    expect(fn () => $this->artisan('sso:report-usage', ['--day' => ['2026-12-07']])->run())->toThrow(RuntimeException::class);
});
