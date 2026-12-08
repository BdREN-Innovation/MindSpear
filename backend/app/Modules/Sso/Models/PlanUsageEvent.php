<?php

namespace App\Modules\Sso\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One use of a metered plan feature (see the plan_usage_events migration).
 *
 * @property int $id
 * @property string $token
 * @property int $user_id
 * @property string $feature
 * @property int $quantity
 * @property string $status
 * @property \Illuminate\Support\Carbon $created_at
 */
class PlanUsageEvent extends Model
{
    public const PENDING = 'pending';

    public const DONE = 'done';

    protected $fillable = ['token', 'user_id', 'feature', 'quantity', 'status'];

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }
}
