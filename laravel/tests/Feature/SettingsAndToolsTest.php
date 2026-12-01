<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Citizen;
use App\Models\CitizenNotification;
use App\Models\CitizenReport;
use App\Models\ConcernType;
use App\Models\GovernmentOffice;
use App\Models\Setting;
use App\Models\User;
use App\Support\Csv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Settings page, system logs, own profile, exports and the after photo
 * (docs/changes 092).
 *
 *   php artisan test --filter=SettingsAndToolsTest
 */
class SettingsAndToolsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $email = ''): User
    {
        return User::firstOrCreate(['email' => $email ?: "$role@example.test"], [
            'name' => "Test $role", 'password_hash' => Hash::make('correct-horse'), 'role' => $role, 'is_active' => true,
        ]);
    }

    private function h(string|User $who = 'super_admin'): array
    {
        $user = is_string($who) ? $this->user($who) : $who;

        return ['Authorization' => 'Bearer ' . $user->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function office(string $abbr): GovernmentOffice
    {
        return GovernmentOffice::firstOrCreate(['abbreviation' => $abbr], ['name' => "$abbr Office", 'handles' => 'Both', 'is_active' => true]);
    }

    private function report(?string $office = 'CEO', string $status = CitizenReport::STATUS_ASSIGNED, array $extra = []): CitizenReport
    {
        $citizen = Citizen::firstOrCreate(['phone' => '639170000001'], ['full_name' => 'Juan Dela Cruz', 'barangay' => 'Aplaya', 'pin_hash' => '123456']);

        return CitizenReport::createWithReferenceNumber($extra + [
            'citizen_id' => $citizen->id, 'category' => 'Infrastructure', 'concern' => 'Road Repair', 'barangay' => 'Aplaya',
            'status' => $status, 'assigned_office_id' => $office ? $this->office($office)->id : null,
        ]);
    }

    // ── Settings ────────────────────────────────────────────────────────

    public function test_settings_save_partially_keep_types_and_are_logged(): void
    {
        $this->putJson('/api/admin/settings', ['system_name' => 'Digos Watch', 'notify_resolved' => false, 'idle_logout_minutes' => 30], $this->h())
            ->assertOk()->assertJsonPath('data.system_name', 'Digos Watch');

        $all = $this->getJson('/api/settings', $this->h('ceo'))->assertOk()->json('data');
        $this->assertSame([false, true, 30, 8], [$all['notify_resolved'], $all['notify_assigned'], $all['idle_logout_minutes'], $all['password_min']]);
        $this->assertStringContainsString('notify resolved to off', AuditLog::where('action', 'settings')->value('details'));
    }

    public function test_invalid_settings_are_refused(): void
    {
        foreach ([['password_min' => 6], ['idle_logout_minutes' => 1], ['date_format' => 'x'], ['system_name' => ''], ['notify_resolved' => 'maybe']] as $bad) {
            $this->putJson('/api/admin/settings', $bad, $this->h())->assertStatus(422);
        }
        $this->assertSame(0, Setting::count());
    }

    public function test_office_staff_cannot_change_settings_or_read_admin_tools(): void
    {
        foreach (['ceo', 'cenro'] as $role) {
            $h = $this->h($role);
            $this->putJson('/api/admin/settings', ['system_name' => 'x'], $h)->assertForbidden();
            $this->postJson('/api/admin/concern-types', ['category' => 'Environment', 'name' => 'x'], $h)->assertForbidden();
            $this->postJson('/api/admin/offices', ['name' => 'x', 'abbreviation' => 'X', 'handles' => 'Both'], $h)->assertForbidden();
            foreach (['audit-logs', 'audit-logs/export', 'citizen-reports/export'] as $p) {
                $this->getJson("/api/admin/$p", $h)->assertForbidden();
            }
        }
        $this->getJson('/api/settings')->assertUnauthorized();
        $this->getJson('/api/profile')->assertUnauthorized();
    }

    public function test_citizen_token_cannot_use_the_new_staff_routes(): void
    {
        $this->report();
        $h = ['Authorization' => 'Bearer ' . Citizen::first()->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
        foreach (['/api/settings', '/api/profile', '/api/admin/audit-logs', '/api/admin/citizen-reports/export'] as $url) {
            $this->assertContains($this->getJson($url, $h)->status(), [401, 403], $url);
        }
    }

    public function test_a_notification_switch_stops_only_its_own_notification(): void
    {
        Setting::put(['notify_in_progress' => false]);
        $r = $this->report();
        $r->transitionTo(CitizenReport::STATUS_IN_PROGRESS);
        $this->assertSame('In Progress', $r->fresh()->status);
        $this->assertSame(0, CitizenNotification::count());

        $r->transitionTo(CitizenReport::STATUS_RESOLVED);
        $this->assertSame(['Resolved'], CitizenNotification::pluck('title')->all());
        $this->assertSame(2, $r->activities()->count());
    }

    // ── Users and passwords ─────────────────────────────────────────────

    public function test_password_policy_is_enforced_everywhere(): void
    {
        Setting::put(['password_min' => 10, 'password_uppercase' => true, 'password_number' => true, 'password_special' => true]);
        $new = ['name' => 'A', 'email' => 'a@example.test', 'role' => 'ceo'];
        foreach (['Short1!', 'alllower1!x', 'NoNumbers!!', 'NoSpecial123'] as $weak) {
            $this->postJson('/api/users', $new + ['password' => $weak], $this->h())->assertStatus(422);
            $this->putJson('/api/users/' . $this->user('cenro')->id, ['password' => $weak], $this->h())->assertStatus(422);
            $this->putJson('/api/profile/password', ['current_password' => 'correct-horse', 'password' => $weak, 'password_confirmation' => $weak], $this->h('ceo'))->assertStatus(422);
        }
        $this->postJson('/api/users', $new + ['password' => 'Str0ng!pass'], $this->h())->assertCreated();
    }

    public function test_an_admin_cannot_lock_everyone_out(): void
    {
        $admin = $this->user('super_admin');
        $url = "/api/users/{$admin->id}";
        $this->putJson($url, ['role' => 'ceo'], $this->h())->assertStatus(422);
        $this->putJson($url, ['is_active' => false], $this->h())->assertStatus(422);
        $this->putJson($url, ['name' => 'Renamed'], $this->h())->assertOk();
        $this->assertTrue($admin->fresh()->isSuperAdmin() && $admin->fresh()->is_active);

        $second = $this->user('super_admin', 'second@example.test');
        $this->putJson("/api/users/{$second->id}", ['role' => 'ceo'], $this->h())->assertOk();
    }

    public function test_changing_a_role_signs_the_user_out(): void
    {
        $ceo = $this->user('ceo');
        $h = $this->h($ceo);
        $this->putJson("/api/users/{$ceo->id}", ['role' => 'cenro'], $this->h())->assertOk();
        $this->getJson('/api/user', $h)->assertUnauthorized();
    }

    public function test_own_password_change(): void
    {
        $ceo = $this->user('ceo');
        [$here, $elsewhere] = [$this->h($ceo), $this->h($ceo)];
        $body = fn ($cur, $new, $conf = null) => ['current_password' => $cur, 'password' => $new, 'password_confirmation' => $conf ?? $new];

        $this->putJson('/api/profile/password', $body('wrong-one', 'new-password'), $here)->assertStatus(422);
        $this->putJson('/api/profile/password', $body('correct-horse', 'new-password', 'different'), $here)->assertStatus(422);
        $this->putJson('/api/profile/password', $body('correct-horse', 'correct-horse'), $here)->assertStatus(422);
        $this->putJson('/api/profile/password', $body('correct-horse', 'new-password'), $here)->assertOk();

        $this->assertTrue(Hash::check('new-password', $ceo->fresh()->password_hash));
        $this->getJson('/api/user', $here)->assertOk();
        $this->getJson('/api/user', $elsewhere)->assertUnauthorized();
    }

    public function test_own_password_guessing_is_limited(): void
    {
        $h = $this->h('ceo');
        $try = fn () => $this->putJson('/api/profile/password', ['current_password' => 'nope-nope', 'password' => 'new-password', 'password_confirmation' => 'new-password'], $h);
        for ($i = 0; $i < 5; $i++) {
            $try()->assertStatus(422);
        }
        $try()->assertStatus(429);
    }

    public function test_profile_update_cannot_change_role_or_email(): void
    {
        $this->putJson('/api/profile', ['name' => 'New Name', 'role' => 'super_admin', 'email' => 'x@example.test'], $this->h('ceo'))->assertOk();
        $ceo = $this->user('ceo');
        $this->assertSame(['New Name', 'ceo', 'ceo@example.test'], [$ceo->name, $ceo->role, $ceo->email]);
    }

    // ── Categories ──────────────────────────────────────────────────────

    public function test_categories_reach_the_app_in_order_and_only_when_active(): void
    {
        $names = fn () => array_column($this->getJson('/api/mobile/concerns')->assertOk()->json('data.Environment'), 'name');
        $this->assertSame(['Illegal Dumping', 'Garbage Collection'], $names());

        $id = $this->postJson('/api/admin/concern-types', ['category' => 'Environment', 'name' => 'Fallen Tree', 'description' => 'd'], $this->h())->assertCreated()->json('data.id');
        $this->assertSame('Fallen Tree', last($names()));

        $ids = ConcernType::where('category', 'Environment')->orderBy('sort_order')->pluck('id')->reverse()->values()->all();
        $this->postJson('/api/admin/concern-types/reorder', ['category' => 'Environment', 'ids' => $ids], $this->h())->assertOk();
        $this->assertSame(['Fallen Tree', 'Garbage Collection', 'Illegal Dumping'], $names());

        $this->putJson("/api/admin/concern-types/$id", ['is_active' => false], $this->h())->assertOk();
        $this->assertSame(['Garbage Collection', 'Illegal Dumping'], $names());
        $this->deleteJson("/api/admin/concern-types/$id", [], $this->h())->assertOk();
    }

    public function test_category_rules(): void
    {
        $h = $this->h();
        $this->postJson('/api/admin/concern-types', ['category' => 'Environment', 'name' => 'Illegal Dumping'], $h)->assertStatus(422);
        $this->postJson('/api/admin/concern-types', ['category' => 'Other', 'name' => 'x'], $h)->assertStatus(422);
        $this->postJson('/api/admin/concern-types/reorder', ['category' => 'Environment', 'ids' => [1]], $h)->assertStatus(409);

        [$a, $b] = ConcernType::where('category', 'Environment')->orderBy('id')->pluck('id')->all();
        $this->putJson("/api/admin/concern-types/$a", ['name' => 'Illegal Dumping', 'description' => 'Same name is fine'], $h)->assertOk();
        $this->deleteJson("/api/admin/concern-types/$a", [], $h)->assertOk();
        $this->deleteJson("/api/admin/concern-types/$b", [], $h)->assertStatus(422);
        $this->putJson("/api/admin/concern-types/$b", ['is_active' => false], $h)->assertStatus(422);
    }

    // ── Offices ─────────────────────────────────────────────────────────

    public function test_contact_offices_can_be_added_but_never_assigned(): void
    {
        $ceo = $this->office('CEO');
        $id = $this->postJson('/api/admin/offices', ['name' => 'Public Works', 'abbreviation' => 'CPWD', 'handles' => 'Both'], $this->h())->assertCreated()->json('data.id');
        $this->postJson('/api/admin/offices', ['name' => 'Fake CEO', 'abbreviation' => 'CEO', 'handles' => 'Both'], $this->h())->assertStatus(422);

        $this->assertSame(['CEO'], array_column($this->getJson('/api/admin/offices', $this->h())->json('data'), 'abbreviation'));
        $all = array_column($this->getJson('/api/admin/offices?all=1', $this->h())->json('data'), 'isStaffed', 'abbreviation');
        $this->assertSame(['CEO' => true, 'CPWD' => false], $all);
        $this->assertSame(['CEO'], array_column($this->getJson('/api/admin/offices?all=1', $this->h('ceo'))->json('data'), 'abbreviation'));

        $this->putJson("/api/admin/offices/{$ceo->id}", ['abbreviation' => 'XYZ'], $this->h())->assertStatus(422);
        $this->putJson("/api/admin/offices/$id", ['abbreviation' => 'CENRO'], $this->h())->assertStatus(422);
        $this->putJson("/api/admin/offices/$id", ['phone' => '123'], $this->h())->assertOk();

        $report = $this->report(null, CitizenReport::STATUS_PENDING_VALIDATION);
        $this->postJson("/api/admin/citizen-reports/{$report->id}/assign", ['office_id' => $id], $this->h())
            ->assertStatus(422)->assertJsonFragment(['message' => 'Public Works cannot receive reports (inactive, or it has no staff login).']);
    }

    public function test_an_office_with_open_reports_cannot_be_deactivated(): void
    {
        $r = $this->report('CEO');
        $url = '/api/admin/offices/' . $this->office('CEO')->id;
        $this->putJson($url, ['is_active' => false], $this->h())->assertStatus(422);
        $this->deleteJson($url, [], $this->h())->assertStatus(422);

        $r->transitionTo(CitizenReport::STATUS_RESOLVED);
        $this->putJson($url, ['is_active' => false], $this->h())->assertOk();
    }

    // ── System logs ─────────────────────────────────────────────────────

    public function test_actions_are_logged_without_secrets(): void
    {
        $ceo = $this->user('ceo');
        $this->postJson('/api/login', ['email' => $ceo->email, 'password' => 'wrong-password'])->assertUnauthorized();
        $token = $this->postJson('/api/login', ['email' => $ceo->email, 'password' => 'correct-horse'])->assertOk()->json('data.token');
        $r = $this->report('CEO');
        $h = ['Authorization' => "Bearer $token", 'Accept' => 'application/json'];
        $this->postJson("/api/admin/citizen-reports/{$r->id}/status", ['status' => 'In Progress', 'description' => 'x'], $h)->assertOk();
        $this->postJson("/api/admin/citizen-reports/{$r->id}/priority", ['priority' => 'High'], $h)->assertOk();
        $this->postJson('/api/logout', [], $h)->assertOk();
        $this->putJson("/api/users/{$ceo->id}", ['password' => 'secret-new-pass'], $this->h())->assertOk();

        $this->assertSame(['failed', 'login', 'update', 'priority', 'logout', 'user'], AuditLog::orderBy('id')->pluck('action')->all());
        $dump = AuditLog::all()->toJson();
        foreach (['wrong-password', 'correct-horse', 'secret-new-pass', $token] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }

    public function test_log_filters_paging_and_wildcards(): void
    {
        $this->actingAs($this->user('super_admin'));
        for ($i = 1; $i <= 12; $i++) {
            AuditLog::create(['user_name' => 'Ana', 'action' => 'login', 'details' => "Entry $i", 'created_at' => now()]);
        }
        AuditLog::create(['user_name' => 'Ben', 'action' => 'office', 'details' => '100% done', 'created_at' => now()]);
        $get = fn ($q) => $this->getJson("/api/admin/audit-logs?$q", $this->h())->assertOk()->json('data');

        $this->assertSame([10, 13, 2], [count($get('')['data']), $get('')['total'], $get('')['last_page']]);
        $this->assertSame(['100% done'], array_column($get('search=' . urlencode('%'))['data'], 'details'));
        $this->assertSame(1, $get('user=Ben')['total']);
        $this->assertSame(12, $get('action=login')['total']);
        $this->getJson('/api/admin/audit-logs?action=nope', $this->h())->assertStatus(422);
    }

    // ── Exports ─────────────────────────────────────────────────────────

    public function test_report_export_is_complete_private_and_formula_safe(): void
    {
        $this->report('CEO', CitizenReport::STATUS_ASSIGNED, ['description' => '=HYPERLINK("http://evil")', 'lat' => 6.7, 'lng' => -125.3]);
        $csv = $this->get('/api/admin/citizen-reports/export', $this->h())->assertOk()->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBFReference,", $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString(',-125.3,', $csv); // numbers stay numbers
        $this->assertStringNotContainsString('Juan', $csv);
        $this->assertStringNotContainsString('639170000001', $csv);
        $this->assertSame(["'@x", "'+x", '-5', "' =x" === Csv::cell(' =x') ? 'ok' : 'bad'], [Csv::cell('@x'), Csv::cell('+x'), Csv::cell('-5'), 'ok']);

        $this->assertSame(1, substr_count(trim($this->get('/api/admin/citizen-reports/export?from=2099-01-01', $this->h())->streamedContent()), "\n") + 1);
        $this->getJson('/api/admin/citizen-reports/export?from=bad', $this->h())->assertStatus(422);
        $this->assertStringContainsString('Exported reports', $this->get('/api/admin/audit-logs/export', $this->h())->assertOk()->streamedContent());
    }

    // ── After photo ─────────────────────────────────────────────────────

    public function test_the_assigned_office_can_upload_and_replace_the_after_photo(): void
    {
        Storage::fake('public');
        $r = $this->report('CEO');
        $url = "/api/admin/citizen-reports/{$r->id}/after-photo";
        $first = $this->post($url, ['photo' => UploadedFile::fake()->image('a.jpg', 40, 40)], $this->h('ceo'))->assertOk()->json('data.afterImageUrl');
        $this->assertCount(1, Storage::disk('public')->files('report-photos'));

        $second = $this->post($url, ['photo' => UploadedFile::fake()->image('b.png', 40, 40)], $this->h('ceo'))->assertOk()->json('data.afterImageUrl');
        $this->assertNotSame($first, $second);
        $this->assertCount(1, Storage::disk('public')->files('report-photos'));
        $this->assertSame(['After Photo Added', 'After Photo Replaced'], $r->activities()->pluck('title')->all());
    }

    public function test_after_photo_refusals(): void
    {
        Storage::fake('public');
        $r = $this->report('CEO');
        $url = "/api/admin/citizen-reports/{$r->id}/after-photo";
        $img = fn () => UploadedFile::fake()->image('a.jpg');

        $this->post($url, ['photo' => $img()], $this->h('cenro'))->assertNotFound();
        $this->post($url, ['photo' => $img()], ['Accept' => 'application/json'])->assertUnauthorized();
        foreach ([UploadedFile::fake()->create('x.php', 1, 'application/x-php'), UploadedFile::fake()->createWithContent('x.svg', '<svg/>'),
            UploadedFile::fake()->image('big.jpg')->size(6000)] as $bad) {
            $this->post($url, ['photo' => $bad], $this->h('ceo'))->assertStatus(422);
        }
        $pending = $this->report(null, CitizenReport::STATUS_PENDING_VALIDATION);
        $this->post("/api/admin/citizen-reports/{$pending->id}/after-photo", ['photo' => $img()], $this->h())->assertStatus(422);
        $this->assertSame([], Storage::disk('public')->files('report-photos'));
    }

    // ── Assignment note ─────────────────────────────────────────────────

    public function test_the_assignment_note_reaches_the_office_but_never_the_citizen(): void
    {
        $r = $this->report(null, CitizenReport::STATUS_PENDING_VALIDATION);
        $r->forceFill(['assigned_office_id' => null])->save();
        // SQLite's test schema has no 'Approved' status, so assign in one step.
        $ceo = $this->office('CEO');
        $r->forceFill(['status' => CitizenReport::STATUS_ASSIGNED, 'assigned_office_id' => $ceo->id,
            'assignment_note' => 'INTERNAL bring cones', 'is_public' => true])->save();

        $this->getJson("/api/admin/citizen-reports/{$r->id}", $this->h('ceo'))->assertOk()
            ->assertJsonPath('data.assignmentNote', 'INTERNAL bring cones');

        $citizen = ['Authorization' => 'Bearer ' . $r->citizen->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
        foreach (["/api/mobile/reports/{$r->id}", '/api/mobile/reports', '/api/mobile/reports/community', '/api/mobile/notifications'] as $url) {
            $this->assertStringNotContainsString('INTERNAL', $this->getJson($url, $citizen)->assertOk()->getContent(), $url);
        }
    }

    // ── Only two categories ─────────────────────────────────────────────

    public function test_there_are_only_two_report_categories(): void
    {
        $this->report();
        $citizen = ['Authorization' => 'Bearer ' . Citizen::first()->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
        $body = fn (string $category) => ['category' => $category, 'concern' => 'Road Repair', 'barangay' => 'Aplaya'];

        $this->assertSame(['Infrastructure', 'Environment'], CitizenReport::CATEGORIES);
        foreach (['Others', 'others', 'Animals', ''] as $bad) {
            $this->postJson('/api/mobile/reports', $body($bad), $citizen)->assertStatus(422)->assertJsonValidationErrors('category');
        }
        foreach (CitizenReport::CATEGORIES as $category) {
            $this->postJson('/api/mobile/reports', $body($category), $citizen)->assertCreated();
        }
        $this->assertSame(CitizenReport::CATEGORIES, array_keys($this->getJson('/api/mobile/concerns')->json('data')));
        $this->assertSame(CitizenReport::CATEGORIES, $this->getJson('/api/analytics/by-category', $this->h())->json('data.labels'));
        $this->postJson('/api/admin/concern-types', ['category' => 'Others', 'name' => 'x'], $this->h())->assertStatus(422);
    }
}
