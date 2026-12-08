<?php

namespace App\Modules\Sso\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Sso\Exceptions\SsoException;
use App\Modules\Sso\Models\PlanUsageEvent;
use App\Modules\Sso\Services\PlanAllowanceClient;
use App\Modules\Sso\Services\PlanLimits;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The person's plan in Mindspear: what the profile shows, and the meter the AI
 * server uses for each generation (with the person's own bearer token):
 *
 *   POST   /api/v1/sso/plan/generations          start: 201 {token}, or 429 plan_limit_reached
 *   POST   /api/v1/sso/plan/generations/{token}  done: it worked, it counts
 *   DELETE /api/v1/sso/plan/generations/{token}  cancel: it failed, it doesn't count
 *
 * The token goes to the AI server only, never to the browser.
 */
class PlanUsageController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        private readonly PlanLimits $limits,
        private readonly PlanAllowanceClient $allowances,
    ) {}

    /** GET /api/v1/sso/plan: the plan's name, upgrade link and each feature's limit and use. */
    public function show(Request $request): JsonResponse
    {
        $allowance = $this->allowances->for($request->user());

        return $this->okResponse([
            'configured' => $this->allowances->isConfigured(),
            'known' => $allowance !== null,
            'enforced' => $this->limits->enforcing(),
            'plan' => $allowance?->plan,
            'upgrade_url' => $allowance?->upgradeUrl ?? config('sso.platform_url') . '/',
            'features' => $allowance ? $this->limits->report($request->user(), $allowance) : [],
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        $event = $this->limits->begin($request->user(), PlanLimits::AI_GENERATIONS);

        return $this->createdResponse(['token' => $event->token]);
    }

    public function done(Request $request, string $token): JsonResponse
    {
        $this->limits->done($this->event($request, $token));

        return $this->okResponse();
    }

    public function cancel(Request $request, string $token): JsonResponse
    {
        $this->limits->cancel($this->event($request, $token));

        return $this->okResponse();
    }

    private function event(Request $request, string $token): PlanUsageEvent
    {
        $event = PlanUsageEvent::query()->where('token', $token)->where('user_id', $request->user()->id)->first();
        if (! $event) {
            throw new SsoException('This generation is not known.', 404, 'not_found');
        }

        return $event;
    }
}
