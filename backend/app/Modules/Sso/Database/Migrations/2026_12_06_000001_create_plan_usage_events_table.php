<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mindspear's own meter for plan features that are used up (AI generations).
 * The limits come from the person's BDREN plan (PlanLimits); this table only
 * counts. A `pending` row is a generation under way: it counts until it is
 * marked done or cancelled, and stops counting once it is older than
 * PlanLimits::PENDING_MINUTES (a lost "done" never costs the person anything).
 * `token` names the row to the AI server; it never reaches the browser, so a
 * person can't cancel a run that worked.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('plan_usage_events', function (Blueprint $table) {
            $table->id();
            $table->string('token', 26)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('feature', 40);
            $table->unsignedInteger('quantity')->default(1);
            $table->string('status', 16);
            $table->timestamps();

            $table->index(['user_id', 'feature', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_usage_events');
    }
};
