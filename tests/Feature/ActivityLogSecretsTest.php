<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Secrets and noise out of the activity log — PROJECT_DOC Section 8, "Audit".
 * Found by the review on Soran's own backup, 2026-12-15; fixed 2026-12-18.
 *
 * Every change to a user stored "the full previous version", and for a user
 * that was the old password hash, the authenticator secret, its recovery codes
 * in plain text and the remember-me token — shown on the log page under
 * "Previous values". And 567 of his 613 "Updated User" entries were his own
 * preference switches, the bell and the token.
 */
class ActivityLogSecretsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->staff = User::factory()->create(['role' => User::ROLE_USER, 'name' => 'Aro']);

        // The log records who did it, and records nothing with nobody signed
        // in — so the changes below are made as the admin, as they would be.
        $this->actingAs($this->admin);
    }

    /** Every activity-log row about this user, newest first. */
    private function entries(User $user)
    {
        return ActivityLog::where('module', 'users')->where('record_id', $user->id)->orderByDesc('id')->get();
    }

    /** Everything the log holds, as one string — a secret anywhere in it is a failure. */
    private function wholeLog(): string
    {
        return ActivityLog::query()->pluck('old_values')->map(fn ($v) => json_encode($v))->implode("\n");
    }

    public function test_a_changed_password_is_logged_without_its_hash(): void
    {
        $oldHash = $this->staff->getAttributes()['password'];

        $this->staff->update(['password' => 'a-new-password-2026']);

        $entry = $this->entries($this->staff)->first();
        $this->assertSame('update', $entry->action, 'the change is still on the record');
        $this->assertSame(ActivityLogger::WITHHELD, $entry->old_values['password']);
        $this->assertStringNotContainsString($oldHash, $this->wholeLog());
        $this->assertStringNotContainsString('$2y$', $this->wholeLog(), 'no password hash anywhere in the log');
    }

    /**
     * ⚠️ The worst of it: the model decrypts the recovery codes, so the
     * observer copied them in plain text — the codes that get somebody past
     * the authenticator without the phone.
     */
    public function test_the_authenticator_secret_and_recovery_codes_are_never_logged(): void
    {
        $this->staff->forceFill([
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_recovery_codes' => ['UM5EN-XWHCD', 'ET7XE-WNSAA'],
            'two_factor_confirmed_at' => now(),
        ])->save();

        // Changed again, so the codes above are now the PREVIOUS values.
        $this->staff->forceFill([
            'two_factor_secret' => 'KRSXG5CTMVRXEZLU',
            'two_factor_recovery_codes' => ['R3O3Q-KUCVL', '3FHSL-P9DNK'],
        ])->save();

        $log = $this->wholeLog();
        foreach (['JBSWY3DPEHPK3PXP', 'UM5EN-XWHCD', 'ET7XE-WNSAA'] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }

        $entry = $this->entries($this->staff)->first();
        $this->assertSame(ActivityLogger::WITHHELD, $entry->old_values['two_factor_secret']);
        $this->assertSame(ActivityLogger::WITHHELD, $entry->old_values['two_factor_recovery_codes']);
    }

    /** 567 of Soran's 613 entries said nothing anybody did. */
    public function test_preferences_the_bell_and_the_token_are_not_logged(): void
    {
        $before = $this->entries($this->staff)->count();

        $this->actingAs($this->staff)->post(route('preferences.theme'), ['theme' => 'dark'])->assertRedirect();

        // Something new for the bell, or opening it moves nothing and this
        // proves nothing about the bell.
        app(ActivityLogger::class)->log(action: 'create', module: 'products', description: 'Created Product Cable', user: $this->admin);
        $this->actingAs($this->staff)->get(route('notifications.index'))->assertOk();
        $this->assertSame((int) ActivityLog::max('id'), (int) $this->staff->refresh()->getAttributes()['notifications_seen_id'], 'the bell really was opened');
        $this->staff->refresh()->forceFill(['remember_token' => 'a-new-token'])->save();
        $this->staff->refresh()->forceFill(['display_currency' => 'USD', 'language' => 'ckb'])->save();

        $this->assertSame('dark', $this->staff->refresh()->theme, 'the preference itself was saved');
        $this->assertSame($before, $this->entries($this->staff)->count(), 'and nothing was logged for any of it');
        $this->assertSame(0, ActivityLog::where('module', 'users')->where('action', 'update')->count(), 'about anybody');
    }

    public function test_a_real_change_is_still_logged_even_beside_a_preference(): void
    {
        $this->staff->update(['is_active' => false, 'theme' => 'dark']);

        $entry = $this->entries($this->staff)->first();
        $this->assertSame('update', $entry->action);
        $this->assertArrayHasKey('is_active', $entry->old_values);
    }

    /** An entry written before this — from a restored backup — still shows nothing. */
    public function test_the_log_page_withholds_secrets_in_an_old_entry(): void
    {
        ActivityLog::create([
            'user_id' => $this->admin->id, 'action' => 'update', 'module' => 'users',
            'record_id' => $this->staff->id, 'description' => 'Updated User Aro',
            'old_values' => ['two_factor_recovery_codes' => ['OLDCO-DE123'], 'password' => '$2y$12$oldhasholdhash', 'is_active' => true],
        ]);

        $page = $this->actingAs($this->admin)->get(route('activity-logs.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString('OLDCO-DE123', $page);
        $this->assertStringNotContainsString('oldhasholdhash', $page);
        $this->assertStringContainsString(ActivityLogger::WITHHELD, $page);
    }

    /** The cleaning of what is already there — migration 000066. */
    public function test_the_migration_cleans_what_is_already_logged(): void
    {
        $row = fn (array $values, string $action = 'update') => DB::table('activity_logs')->insertGetId([
            'user_id' => $this->admin->id, 'action' => $action, 'module' => 'users',
            'record_id' => $this->staff->id, 'description' => 'Updated User Aro',
            'old_values' => json_encode($values), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $secret = $row(['two_factor_secret' => 'eyJpdiI6', 'two_factor_recovery_codes' => ['UM5EN-XWHCD'], 'two_factor_confirmed_at' => null]);
        $password = $row(['email' => 'aro@email.com', 'password' => '$2y$12$abcdefghijk', 'updated_at' => '2026-08-27']);
        $bell = $row(['notifications_seen_id' => 3128, 'updated_at' => '2026-11-25']);
        $currency = $row(['display_currency' => 'USD', 'updated_at' => '2026-11-12']);
        $token = $row(['remember_token' => 'Lp4rYDK66X5Z']);
        $real = $row(['is_active' => true, 'updated_at' => '2026-08-27']);
        $product = DB::table('activity_logs')->insertGetId([
            'user_id' => $this->admin->id, 'action' => 'update', 'module' => 'products',
            'record_id' => 1, 'description' => 'Updated Product', 'old_values' => json_encode(['language' => 'x']),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (require database_path('migrations/2026_01_01_000066_withhold_secrets_from_the_activity_log.php'))->up();

        $read = fn (int $id) => json_decode((string) DB::table('activity_logs')->where('id', $id)->value('old_values'), true);

        $this->assertSame(ActivityLogger::WITHHELD, $read($secret)['two_factor_secret']);
        $this->assertSame(ActivityLogger::WITHHELD, $read($secret)['two_factor_recovery_codes']);
        $this->assertSame(ActivityLogger::WITHHELD, $read($password)['password']);
        $this->assertSame('aro@email.com', $read($password)['email'], 'what is not secret stays');
        $this->assertSame(['is_active' => true, 'updated_at' => '2026-08-27'], $read($real));

        foreach (['the bell' => $bell, 'a preference' => $currency, 'the token' => $token] as $what => $id) {
            $this->assertFalse(DB::table('activity_logs')->where('id', $id)->exists(), "{$what} alone said nothing");
        }

        $this->assertTrue(DB::table('activity_logs')->where('id', $product)->exists(), 'only users are touched');
    }
}
