<?php

namespace App\Models\Concerns;

use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tenant safety net — applied to any model with a `school_id` column.
 *
 *   - Read scope: every SELECT auto-filters to the current school when
 *     TenantContext is set. Forgetting a `where('school_id', …)` in a
 *     future controller can no longer leak cross-tenant rows.
 *
 *   - Write guard: the `saving` event throws if the row's `school_id`
 *     doesn't match the current TenantContext. Catches accidental
 *     wrong-school writes from controllers, mass-assignment, etc.
 *
 * Both are no-ops outside an authenticated request (CLI, queue workers,
 * signup, webhooks). For privileged code paths that must legitimately
 * touch multiple schools (e.g., a Chapa webhook resolving a tx_ref),
 * wrap the work in `TenantContext::runWithout(fn () => …)`.
 */
trait BelongsToSchool
{
    public static function bootBelongsToSchool(): void
    {
        // ── Read scope ─────────────────────────────────────────────
        static::addGlobalScope('school', function (Builder $q) {
            if ($id = TenantContext::get()) {
                $q->where($q->getModel()->qualifyColumn('school_id'), $id);
            }
        });

        // ── Write guard ────────────────────────────────────────────
        // Fires on both create and update. Bulk inserts via
        // `Model::insert($rows)` skip events, so controllers that bulk-
        // insert must still validate `school_id` themselves (we already
        // do — see SmsService::broadcast and AttendanceController::save).
        static::saving(function ($model) {
            $ctx = TenantContext::get();
            if ($ctx === null) {
                return;
            }       // CLI / signup / webhook
            $rowSchool = $model->getAttribute('school_id');
            if ($rowSchool !== null && $rowSchool !== $ctx) {
                throw new \RuntimeException(
                    'Cross-tenant write blocked: model school_id='
                    .$rowSchool.' but context='.$ctx
                );
            }
        });
    }
}
