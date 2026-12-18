<?php

namespace App\Models;

use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'recipient_id', 'action', 'module', 'tier', 'record_id', 'description', 'old_values', 'ip_address'])]
class ActivityLog extends Model
{
    protected function casts(): array
    {
        return ['old_values' => 'array'];
    }

    /**
     * The previous values as the log page shows them, with a user's secrets
     * withheld even in an entry written before they were — Section 8, "Audit",
     * 2026-12-18. Migration 000066 cleans the stored ones; this is so a backup
     * restored from before it, or an entry it missed, still shows nothing.
     *
     * @return array<string, mixed>|null
     */
    public function shownOldValues(): ?array
    {
        $values = $this->old_values;

        if ($values === null || $this->module !== 'users') {
            return $values;
        }

        return ActivityLogger::withhold(new User, $values);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
