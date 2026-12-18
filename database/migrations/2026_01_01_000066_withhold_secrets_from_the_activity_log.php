<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Secrets and noise out of the activity log — PROJECT_DOC Section 8, "Audit",
 * found by the review 2026-12-15, fixed 2026-12-18 (Soran: "Start problem 3").
 *
 * Every change to a user stored its previous values, and for a user those were
 * the old password hash, the authenticator secret, the recovery codes in plain
 * text and the remember-me token. The log page showed them. The code no longer
 * writes them; this cleans what it already wrote:
 *
 * - a secret in an old entry becomes `[withheld]`, so the entry still says it
 *   changed;
 * - an entry that held nothing but a user's own preference switch, the bell's
 *   place or the token turning over is removed — it never said anything. On
 *   Soran's shop that was 567 of 613.
 *
 * The lists are written out here rather than read from the model: a migration
 * runs against whatever the model has become by then, and must do today what
 * it does today.
 */
return new class extends Migration
{
    private const WITHHELD = '[withheld]';

    private const SECRET = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    private const QUIET = [
        'display_currency', 'language', 'theme', 'items_per_page', 'date_language',
        'clock_24_hour', 'adhkar_every', 'adhkar_off', 'notify_tiers',
        'notifications_seen_id', 'remember_token', 'updated_at',
    ];

    public function up(): void
    {
        DB::table('activity_logs')
            ->where('module', 'users')
            ->whereNotNull('old_values')
            ->orderBy('id')
            ->chunkById(500, function ($entries) {
                foreach ($entries as $entry) {
                    $values = json_decode((string) $entry->old_values, true);

                    if (! is_array($values)) {
                        continue;
                    }

                    if ($entry->action === 'update' && array_diff(array_keys($values), self::QUIET) === []) {
                        DB::table('activity_logs')->where('id', $entry->id)->delete();

                        continue;
                    }

                    $withheld = false;

                    foreach (self::SECRET as $field) {
                        if (array_key_exists($field, $values) && $values[$field] !== self::WITHHELD) {
                            $values[$field] = self::WITHHELD;
                            $withheld = true;
                        }
                    }

                    if ($withheld) {
                        DB::table('activity_logs')->where('id', $entry->id)
                            ->update(['old_values' => json_encode($values)]);
                    }
                }
            });
    }

    /** A withheld secret cannot be put back, and should not be. */
    public function down(): void {}
};
