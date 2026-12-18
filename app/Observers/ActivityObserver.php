<?php

namespace App\Observers;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\Swap;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Model;

/**
 * Section 4: activity_logs records every create, update and delete.
 *
 * Registered per model in AppServiceProvider rather than globally, so noisy
 * internal tables — stock_movements, stock_batches, account_transactions —
 * stay out of the log. Those already have their own audit trail; duplicating
 * them here would bury the entries Soran actually wants to read.
 */
class ActivityObserver
{
    public function __construct(private ActivityLogger $logger) {}

    public function created(Model $model): void
    {
        $this->logger->logModel('create', $model);
    }

    public function updated(Model $model): void
    {
        $changed = $model->getChanges();

        // Ignore touch-only saves, and the cached columns the engine rewrites
        // on every movement — products.quantity and the balance caches would
        // otherwise flood the log with entries nobody asked for.
        //
        // Which columns those are depends on the model, and the list used to
        // not care: `quantity` is a cache on a product and the whole point of a
        // stock adjustment, so correcting an adjustment from 5 to 3 — the one
        // change most worth having a record of — went unlogged.
        $noise = ['updated_at', ...match (true) {
            $model instanceof Product => ['quantity'],
            $model instanceof Customer,
            $model instanceof Supplier => ['balance'],
            $model instanceof Sale,
            $model instanceof Purchase => ['status'],
            // The service writes all three on the same save every time it lays
            // a swap down, so without this every "create" would be followed a
            // millisecond later by an "update" saying nothing.
            $model instanceof Swap => ['replacement_cost', 'faulty_cost', 'purchase_return_id'],
            // ⚠️ Their own preferences, the bell, the remember token —
            // Section 8, "Audit", 2026-12-18. 567 of Soran's 613 entries.
            $model instanceof User => User::QUIET,
            default => [],
        }];

        if (empty(array_diff(array_keys($changed), $noise))) {
            return;
        }

        // Section 8: every edit stores the full previous version in old_values
        // — except a secret's value. ⚠️ On a user the previous password hash,
        // the authenticator secret and the recovery codes IN PLAIN TEXT (the
        // model decrypts them) were stored, and the log page showed them.
        $this->logger->logModel(
            'update',
            $model,
            oldValues: ActivityLogger::withhold($model, array_intersect_key($model->getOriginal(), $changed)),
        );
    }

    public function deleted(Model $model): void
    {
        $this->logger->logModel('delete', $model);
    }

    public function restored(Model $model): void
    {
        $this->logger->logModel('restore', $model);
    }
}
