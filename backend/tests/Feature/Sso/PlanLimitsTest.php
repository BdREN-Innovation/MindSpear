<?php

use App\Deck\Participants\ParticipantPresence;
use App\Models\Deck\Deck;
use App\Models\Deck\DeckParticipant;
use App\Models\Deck\DeckSession;
use App\Models\User;
use App\Modules\FileLibrary\Services\QuotaService;
use App\Modules\Sso\Models\PlanUsageEvent;
use App\Modules\Sso\Models\SsoIdentity;
use Carbon\CarbonImmutable;
use Database\Factories\Deck\DeckFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/*
 * The BDREN plan's Mindspear limits (PlanLimits): set per plan in the bdren.ai
 * admin panel, read from the allowance API, counted here.
 */

uses(DatabaseTransactions::class);

const PL_ISSUER = 'https://auth.plan.test';
const PL_API = 'https://api.plan.test/api/v1';

beforeEach(function () {
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    Storage::fake('local');
    config([
        'cache.default' => 'array',
        'broadcasting.default' => 'null',
        'sso.enabled' => true,
        'sso.issuer' => PL_ISSUER,
        'sso.connect_url' => null,
        'sso.api_url' => PL_API,
        'sso.product' => 'mindspear',
        'sso.product_api_key' => 'product-key',
        'sso.platform_url' => 'https://bdren.plan.test',
        'sso.enforce_entitlements' => true,
        'sso.fail_open' => true,
        'sso.usage_timezone' => 'Asia/Dhaka',
        'file_library.disk' => 'local',
        'file_library.default_quota_mb' => 100,
    ]);

    // What bdren.ai answers: the person's plan (limits), the Free plan in the catalog, and whether it is up.
    $this->limits = [];
    $this->freeLimits = [];
    $this->bdrenDown = false;
    $this->unknownToBdren = false;
    $this->allowanceCalls = 0;
    Http::fake(function (HttpRequest $request) {
        if ($this->bdrenDown) {
            return Http::response('', 503);
        }
        if (str_ends_with($request->url(), '/entitlements/allowance/')) {
            $this->allowanceCalls++;
            expect($request->header('X-Product-Api-Key')[0])->toBe('product-key');

            return $this->unknownToBdren
                ? Http::response(['error' => 'user_not_found'], 404)
                : Http::response(plAllowance($this->limits));
        }
        if (str_ends_with($request->url(), '/catalog/products/')) {
            return Http::response(plCatalog($this->freeLimits));
        }

        return Http::response('', 404);
    });
});

function plUser(bool $linked = true): User
{
    $user = User::create([
        'first_name' => 'Plan',
        'last_name' => 'User',
        'email' => 'plan-' . str()->uuid() . '@example.test',
        'email_verified_at' => now(),
        'is_verified' => true,
        'password' => Hash::make('password'),
    ]);
    if ($linked) {
        SsoIdentity::create([
            'user_id' => $user->id, 'issuer' => PL_ISSUER, 'subject' => 'sub-' . $user->id,
            'email' => $user->email, 'email_verified' => true, 'linked_via' => SsoIdentity::VIA_SUBJECT,
        ]);
    }

    return $user;
}

/** The allowance API body for `$limits`, with calendar windows like bdren.ai gives Free. */
function plAllowance(array $limits): array
{
    $local = CarbonImmutable::now('Asia/Dhaka')->startOfDay();
    $windows = [
        'day' => [$local, $local->addDay()],
        'week' => [$local->startOfWeek(CarbonImmutable::MONDAY), $local->startOfWeek(CarbonImmutable::MONDAY)->addWeek()],
        'month' => [$local->startOfMonth(), $local->startOfMonth()->addMonthNoOverflow()],
        'lifetime' => [CarbonImmutable::create(2020, 1, 1), null],
    ];

    return [
        'product' => 'mindspear',
        'plan_source' => 'free',
        'package' => ['slug' => 'free', 'name' => 'Free', 'version' => 5],
        'limits' => $limits,
        'windows' => array_map(fn ($w) => ['start' => $w[0]->utc()->format('Y-m-d\TH:i:s\Z'), 'end' => $w[1]?->utc()->format('Y-m-d\TH:i:s\Z')], $windows),
        'upgrade_url' => 'https://bdren.plan.test/pricing',
        'etag' => 'e',
    ];
}

/** The public catalog with a free all-in-one package holding `$limits` ({feature: {period: value}}). */
function plCatalog(array $limits): array
{
    $rows = [];
    foreach ($limits as $feature => $periods) {
        foreach ($periods as $period => $value) {
            $rows[] = ['feature_key' => $feature, 'feature_name' => $feature, 'unit' => 'x', 'limit_value' => $value, 'limit_period' => $period];
        }
    }
    $features = array_map(fn ($key) => ['key' => $key, 'name' => $key, 'unit' => 'x', 'description' => ''], ['ai_generations', 'document_imports', 'decks', 'storage_mb', 'live_players']);

    return [
        'products' => [
            ['slug' => 'synapse', 'features' => [['key' => 'ai_credits']]],
            ['slug' => 'mindspear', 'features' => $features],
        ],
        'bundles' => [
            ['name' => 'Pro', 'slug' => 'pro', 'billing_interval' => 'monthly', 'apps' => [['slug' => 'mindspear']], 'limits' => []],
            ['name' => 'Free', 'slug' => 'free', 'billing_interval' => 'free', 'apps' => [['slug' => 'synapse'], ['slug' => 'mindspear']],
                'limits' => array_merge($rows, [['feature_key' => 'ai_credits', 'limit_value' => 813008, 'limit_period' => 'lifetime']])],
        ],
        'plans' => [],
    ];
}

function plStart()
{
    return test()->postJson('/api/v1/sso/plan/generations');
}

describe('AI generations', function () {
    it('counts each generation and refuses past the monthly limit', function () {
        $this->limits = ['ai_generations' => ['monthly' => 2, 'daily' => 5]];
        Sanctum::actingAs(plUser());

        plStart()->assertCreated()->assertJsonPath('status', true);
        expect(plStart()->assertCreated()->json('data.token'))->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/');

        plStart()->assertStatus(429)
            ->assertJsonPath('data.code', 'plan_limit_reached')
            ->assertJsonPath('data.feature', 'ai_generations')
            ->assertJsonPath('data.limit', 2)
            ->assertJsonPath('data.used', 2)
            ->assertJsonPath('data.period', 'monthly')
            ->assertJsonPath('data.upgrade_url', 'https://bdren.plan.test/pricing')
            ->assertJsonPath('message', fn ($m) => str_starts_with($m, "You've used all 2 AI generations your Free plan gives this month. More on 1 "));
        expect(PlanUsageEvent::count())->toBe(2);
    });

    it('names the daily limit when that is the one used up', function () {
        $this->limits = ['ai_generations' => ['monthly' => 50, 'daily' => 1]];
        Sanctum::actingAs(plUser());

        plStart()->assertCreated();
        plStart()->assertStatus(429)
            ->assertJsonPath('data.period', 'daily')
            ->assertJsonPath('message', "You've used all 1 AI generations your Free plan gives today. More tomorrow, or upgrade your BDREN plan.");
    });

    it('gives a failed generation back and keeps one that worked', function () {
        $this->limits = ['ai_generations' => ['monthly' => 1]];
        Sanctum::actingAs(plUser());

        $failed = plStart()->assertCreated()->json('data.token');
        $this->deleteJson("/api/v1/sso/plan/generations/{$failed}")->assertOk();
        $worked = plStart()->assertCreated()->json('data.token');
        $this->postJson("/api/v1/sso/plan/generations/{$worked}")->assertOk();
        // Too late to give it back once it is done.
        $this->deleteJson("/api/v1/sso/plan/generations/{$worked}")->assertOk();

        plStart()->assertStatus(429);
        expect(PlanUsageEvent::sole()->status)->toBe(PlanUsageEvent::DONE);
    });

    it('stops counting a run that never said how it ended', function () {
        $this->limits = ['ai_generations' => ['monthly' => 1]];
        Sanctum::actingAs(plUser());

        plStart()->assertCreated();
        plStart()->assertStatus(429);
        $this->travel(11)->minutes();
        plStart()->assertCreated();
    });

    it('lets nobody else finish or cancel a run', function () {
        $this->limits = ['ai_generations' => ['monthly' => 1]];
        Sanctum::actingAs(plUser());
        $token = plStart()->json('data.token');

        Sanctum::actingAs(plUser());
        $this->deleteJson("/api/v1/sso/plan/generations/{$token}")->assertNotFound();
        $this->postJson("/api/v1/sso/plan/generations/{$token}")->assertNotFound();
        expect(PlanUsageEvent::sole()->status)->toBe(PlanUsageEvent::PENDING);
    });

    it('says the plan has none when the limit is 0', function () {
        $this->limits = ['ai_generations' => ['monthly' => 0]];
        Sanctum::actingAs(plUser());

        plStart()->assertStatus(429)->assertJsonPath('message', "Your Free plan doesn't include AI generations. Upgrade your BDREN plan to use them.");
    });

    it('only logs while limits are not enforced', function () {
        config(['sso.enforce_entitlements' => false]);
        $this->limits = ['ai_generations' => ['monthly' => 0]];
        $user = plUser();
        Sanctum::actingAs($user);
        Log::spy();

        plStart()->assertCreated();
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => $message === 'plan_limits.would_refuse'
            && $context['user_id'] === $user->id && $context['feature'] === 'ai_generations' && $context['limit'] === 0);
    });

    it('is unlimited when the plan sets no limit', function () {
        $this->limits = ['decks' => ['lifetime' => 20]];
        Sanctum::actingAs(plUser());

        foreach (range(1, 3) as $i) {
            plStart()->assertCreated();
        }
    });
});

describe('decks', function () {
    it('caps the quizzes and quests a person keeps, on every way to a new one', function () {
        $this->limits = ['decks' => ['lifetime' => 1]];
        Sanctum::actingAs(plUser());

        $first = $this->postJson('/api/v1/quizzes', [])->assertCreated()->json('data.deck.id');
        $this->postJson('/api/v1/quests', [])->assertStatus(429)
            ->assertJsonPath('data.code', 'plan_limit_reached')
            ->assertJsonPath('message', 'Your Free plan keeps up to 1 quizzes and quests. Delete one you no longer need, or upgrade your BDREN plan for more.');
        $this->postJson("/api/v1/quizzes/{$first}/duplicate")->assertStatus(429);

        $this->deleteJson("/api/v1/quizzes/{$first}")->assertOk();
        $this->postJson('/api/v1/quests', [])->assertCreated();
    });

    it('caps copies from Discover too', function () {
        $this->limits = ['decks' => ['lifetime' => 0]];
        $shared = Deck::factory()->ownedBy(DeckFactory::newOwner())->state(['product' => Deck::PRODUCT_QUIZ, 'visibility' => Deck::VISIBILITY_PUBLIC])->create();
        Sanctum::actingAs(plUser());

        $this->postJson("/api/v1/quizzes/public/{$shared->id}/copy")->assertStatus(429);
    });

    it('holds people bdren.ai does not know to the Free plan in the catalog', function () {
        $this->freeLimits = ['decks' => ['lifetime' => 1]];
        Sanctum::actingAs(plUser(linked: false));

        $this->postJson('/api/v1/quizzes', [])->assertCreated();
        $this->postJson('/api/v1/quizzes', [])->assertStatus(429)->assertJsonPath('data.limit', 1);
        expect($this->allowanceCalls)->toBe(0);
    });

    it('gives Free to a linked person who never signed in to bdren.ai', function () {
        $this->freeLimits = ['decks' => ['lifetime' => 1]];
        $this->limits = ['decks' => ['lifetime' => 50]];
        $this->unknownToBdren = true;
        Sanctum::actingAs(plUser());

        $this->postJson('/api/v1/quizzes', [])->assertCreated();
        $this->postJson('/api/v1/quizzes', [])->assertStatus(429);
    });
});

describe('My Files', function () {
    it('counts documents added, deleted ones included, but not images or the same bytes again', function () {
        $this->limits = ['document_imports' => ['monthly' => 1]];
        Sanctum::actingAs(plUser());
        $upload = fn (UploadedFile $file) => $this->post('/api/v1/library/files', ['file' => $file], ['Accept' => 'application/json']);

        $notes = $upload(UploadedFile::fake()->createWithContent('notes.txt', "Photosynthesis turns light into energy.\n"))->assertCreated();
        $upload(UploadedFile::fake()->createWithContent('again.txt', "Photosynthesis turns light into energy.\n"))->assertCreated();
        $upload(UploadedFile::fake()->image('diagram.png', 20, 20))->assertCreated();
        $this->deleteJson('/api/v1/library/files/' . $notes->json('data.file.id'))->assertOk();

        $upload(UploadedFile::fake()->createWithContent('other.txt', "Cells divide by mitosis.\n"))->assertStatus(429)
            ->assertJsonPath('data.feature', 'document_imports')
            ->assertJsonPath('message', fn ($m) => str_starts_with($m, "You've used all 1 document uploads your Free plan gives this month."));
    });

    it('takes the space from the plan, below a Super Admin override, only while enforced', function () {
        $this->limits = ['storage_mb' => ['lifetime' => 50]];
        $user = plUser();
        $quota = app(QuotaService::class);

        expect($quota->limitFor($user))->toBe(50 * 1024 * 1024);
        $user->forceFill(['storage_quota_bytes' => 7])->save();
        expect($quota->limitFor($user))->toBe(7);

        $user->forceFill(['storage_quota_bytes' => null])->save();
        config(['sso.enforce_entitlements' => false]);
        expect($quota->limitFor($user))->toBe(100 * 1024 * 1024);
    });

    it('keeps Mindspear\'s default when the plan sets no space', function () {
        $this->limits = ['decks' => ['lifetime' => 3]];

        expect(app(QuotaService::class)->limitFor(plUser()))->toBe(100 * 1024 * 1024);
    });
});

describe('live games', function () {
    it('caps the players in the room by the host\'s plan, and always lets a player back in', function () {
        Event::fake();
        $this->limits = ['live_players' => ['lifetime' => 1]];
        $host = plUser();
        $deck = Deck::factory()->ownedBy($host)->state(['product' => Deck::PRODUCT_QUEST])->create();
        $session = DeckSession::factory()->create(['deck_id' => $deck->id, 'host_user_id' => $host->id, 'status' => DeckSession::STATUS_LIVE, 'started_at' => now()]);
        $join = fn (array $headers = []) => $this->postJson("/api/v1/quest-sessions/{$session->id}/participants/join", [
            'join_code' => $session->join_code, 'display_name' => 'Player', 'emoji_avatar' => '🦊',
        ], $headers);

        $token = $join()->assertCreated()->json('data.participant_token');
        $join()->assertStatus(429)->assertJsonPath('data.code', 'plan_limit_reached')
            ->assertJsonPath('message', 'This game is full: it can have 1 players at once.');
        $join(['X-Participant-Token' => $token])->assertOk()->assertJsonPath('data.participant_token', $token);

        app(ParticipantPresence::class)->leave($session, DeckParticipant::sole());
        $join()->assertCreated();
    });
});

describe('profile and bdren.ai', function () {
    it('shows the plan with each feature\'s limit and use', function () {
        $this->limits = [
            'ai_generations' => ['monthly' => 5, 'daily' => 2],
            'decks' => ['lifetime' => 20],
            'live_players' => ['lifetime' => 50],
        ];
        Sanctum::actingAs(plUser());
        plStart();

        $features = collect($this->getJson('/api/v1/sso/plan')->assertOk()
            ->assertJsonPath('data.plan', 'Free')
            ->assertJsonPath('data.enforced', true)
            ->json('data.features'))->keyBy('feature');

        expect($features['ai_generations'])->toMatchArray(['limit' => 2, 'used' => 1, 'remaining' => 1, 'period' => 'daily'])
            ->and($features['ai_generations']['reset_at'])->not->toBeNull()
            ->and(array_column($features['ai_generations']['windows'], 'period'))->toBe(['monthly', 'daily'])
            ->and($features['ai_generations']['windows'][0])->toMatchArray(['limit' => 5, 'used' => 1, 'remaining' => 4])
            ->and($features['decks'])->toMatchArray(['limit' => 20, 'used' => 0, 'remaining' => 20, 'reset_at' => null])
            ->and($features['live_players'])->toMatchArray(['limit' => 50, 'used' => null])
            ->and($features['storage_mb'])->toMatchArray(['limit' => null, 'used' => 0]);
    });

    it('asks bdren.ai again after a while, and uses the last answer while it is down', function () {
        $this->limits = ['decks' => ['lifetime' => 0]];
        Sanctum::actingAs(plUser());

        $this->postJson('/api/v1/quizzes', [])->assertStatus(429);
        $this->postJson('/api/v1/quizzes', [])->assertStatus(429);
        expect($this->allowanceCalls)->toBe(1);

        $this->travel(6)->minutes();
        $this->bdrenDown = true;
        $this->postJson('/api/v1/quizzes', [])->assertStatus(429);
    });

    it('limits nothing when bdren.ai is down and nothing is kept, unless told to fail closed', function () {
        $this->bdrenDown = true;
        Sanctum::actingAs(plUser());

        $this->postJson('/api/v1/quizzes', [])->assertCreated();

        config(['sso.fail_open' => false]);
        $this->postJson('/api/v1/quizzes', [])->assertStatus(503)->assertJsonPath('data.code', 'entitlements_unavailable');
    });

    it('limits nothing while SSO is off', function () {
        config(['sso.enabled' => false]);
        $this->limits = ['decks' => ['lifetime' => 0]];
        Sanctum::actingAs(plUser());

        $this->postJson('/api/v1/quizzes', [])->assertCreated();
        expect($this->allowanceCalls)->toBe(0);
    });
});
