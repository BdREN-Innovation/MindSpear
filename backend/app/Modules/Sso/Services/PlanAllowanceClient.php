<?php

namespace App\Modules\Sso\Services;

use App\Models\User;
use App\Modules\Sso\Models\SsoIdentity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Reads a person's plan from bdren.ai (POST /entitlements/allowance/, with the
 * product API key) and keeps it for sso.allowance_cache_seconds. People
 * bdren.ai doesn't know (no linked BDREN identity, or never signed in there)
 * get the Free plan's limits from the public catalog. When bdren.ai can't be
 * reached the last answer is used, up to a day old; with none, null.
 */
class PlanAllowanceClient
{
    /** The last good answer is kept this long, for when bdren.ai is down. */
    private const KEEP_SECONDS = 86400;

    public function __construct(private readonly SsoHttp $http) {}

    public function isConfigured(): bool
    {
        return config('sso.enabled') && config('sso.api_url') && config('sso.product_api_key');
    }

    /** The person's plan, or null when it is not known (not configured, or bdren.ai down with nothing kept). */
    public function for(User $user): ?PlanAllowance
    {
        if (! $this->isConfigured()) {
            return null;
        }
        $identity = SsoIdentity::forUser($user);
        if (! $identity) {
            return $this->free();
        }

        $key = 'plan_allowance:' . $user->id;
        $kept = Cache::get($key);
        $keptAllowance = is_array($kept) ? PlanAllowance::fromArray($kept['allowance']) : null;
        if ($keptAllowance && $kept['at'] > time() - (int) config('sso.allowance_cache_seconds', 300) && ! $keptAllowance->stale()) {
            return $keptAllowance;
        }

        $body = $this->post('/entitlements/allowance/', [
            'product' => config('sso.product'),
            'issuer' => $identity->issuer,
            'zitadel_subject' => $identity->subject,
        ]);
        if ($body === 'user_not_found') {
            // Linked here but never signed in to bdren.ai: bdren.ai would give them Free.
            return $this->free();
        }
        if (! is_array($body)) {
            return $keptAllowance;
        }

        $allowance = PlanAllowance::fromApi($body, $this->upgradeUrl());
        Cache::put($key, ['at' => time(), 'allowance' => $allowance->toArray()], self::KEEP_SECONDS);

        return $allowance;
    }

    /** Forget a person's kept plan (after a plan change notice, or in tests). */
    public function forget(User $user): void
    {
        Cache::forget('plan_allowance:' . $user->id);
    }

    /** The Free plan, from bdren.ai's public catalog: the free all-in-one package that includes this app. */
    public function free(): ?PlanAllowance
    {
        $key = 'plan_allowance:free';
        $kept = Cache::get($key);
        if (! is_array($kept) || $kept['at'] <= time() - (int) config('sso.allowance_cache_seconds', 300)) {
            $fresh = $this->freeFromCatalog();
            if ($fresh !== null) {
                $kept = ['at' => time()] + $fresh;
                Cache::put($key, $kept, self::KEEP_SECONDS);
            }
        }
        if (! is_array($kept)) {
            return null;
        }

        return PlanAllowance::calendar($kept['limits'], $kept['plan'], $this->upgradeUrl(), (string) config('sso.usage_timezone', 'Asia/Dhaka'));
    }

    /** @return array{limits: array, plan: ?string}|null */
    private function freeFromCatalog(): ?array
    {
        [$request, $url] = $this->http->to(config('sso.api_url') . '/catalog/products/');
        try {
            $response = $request->get($url);
        } catch (ConnectionException $e) {
            Log::warning('sso.plan.catalog_unreachable', ['error' => $e->getMessage()]);

            return null;
        }
        if (! $response->successful()) {
            Log::warning('sso.plan.catalog_failed', ['http_status' => $response->status()]);

            return null;
        }

        $product = (string) config('sso.product');
        $features = [];
        foreach ((array) $response->json('products') as $item) {
            if (($item['slug'] ?? null) === $product) {
                $features = array_column((array) ($item['features'] ?? []), 'key');
            }
        }
        foreach ((array) $response->json('bundles') as $bundle) {
            $apps = array_column((array) ($bundle['apps'] ?? []), 'slug');
            if (($bundle['billing_interval'] ?? null) !== 'free' || ! in_array($product, $apps, true)) {
                continue;
            }
            $limits = [];
            foreach ((array) ($bundle['limits'] ?? []) as $limit) {
                if (in_array($limit['feature_key'] ?? null, $features, true)) {
                    $limits[$limit['feature_key']][$limit['limit_period']] = (int) $limit['limit_value'];
                }
            }

            return ['limits' => $limits, 'plan' => $bundle['name'] ?? null];
        }

        // No free plan offered: nothing to hold people without a plan to.
        return ['limits' => [], 'plan' => null];
    }

    private function upgradeUrl(): string
    {
        return config('sso.platform_url') . '/';
    }

    /** The JSON body, 'user_not_found', or null when bdren.ai can't answer. */
    private function post(string $path, array $body): array|string|null
    {
        [$request, $url] = $this->http->to(config('sso.api_url') . $path);
        try {
            $response = $request->withHeaders(['X-Product-Api-Key' => config('sso.product_api_key')])->asJson()->post($url, $body);
        } catch (ConnectionException $e) {
            Log::warning('sso.plan.unreachable', ['path' => $path, 'error' => $e->getMessage()]);

            return null;
        }
        if ($response->status() === 404 && $response->json('error') === 'user_not_found') {
            return 'user_not_found';
        }
        if (! $response->successful() || ! is_array($response->json())) {
            Log::warning('sso.plan.failed', ['path' => $path, 'http_status' => $response->status()]);

            return null;
        }

        return $response->json();
    }
}
