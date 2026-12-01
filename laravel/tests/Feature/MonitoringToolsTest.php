<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AuditLog;
use App\Models\Citizen;
use App\Models\CitizenReport as R;
use App\Models\GovernmentOffice;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Announcements, overdue tracking, possible duplicates and the printable
 * summary (docs/changes 097-100).
 *
 *   php artisan test --filter=MonitoringToolsTest
 */
class MonitoringToolsTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 6.75;
    private const LNG = 125.35;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 10:00', 'Asia/Manila')->utc());
    }

    private function h(string $role = 'super_admin'): array
    {
        $user = User::firstOrCreate(['email' => "$role@example.test"], [
            'name' => "Test $role", 'password_hash' => Hash::make('correct-horse'), 'role' => $role, 'is_active' => true,
        ]);

        return ['Authorization' => 'Bearer ' . $user->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function citizen(): Citizen
    {
        return Citizen::firstOrCreate(['phone' => '639170000001'], ['full_name' => 'Juan Dela Cruz', 'barangay' => 'Aplaya', 'pin_hash' => '123456']);
    }

    private function office(string $abbr): GovernmentOffice
    {
        return GovernmentOffice::firstOrCreate(['abbreviation' => $abbr], ['name' => "$abbr Office", 'handles' => 'Both', 'is_active' => true]);
    }

    /** $days = how long ago it was assigned (null = not assigned). */
    private function report(array $extra = [], ?string $office = null, ?float $days = null): R
    {
        $submitted = $extra['created_at'] ?? null;
        unset($extra['created_at']);
        $r = R::createWithReferenceNumber($extra + [
            'citizen_id' => $this->citizen()->id, 'category' => 'Infrastructure', 'concern' => 'Road Repair', 'barangay' => 'Aplaya',
            'status' => $office ? R::STATUS_ASSIGNED : R::STATUS_PENDING_VALIDATION,
            'assigned_office_id' => $office ? $this->office($office)->id : null,
            'assigned_at' => $days === null ? null : now()->subMinutes((int) ($days * 1440)),
        ]);
        if ($submitted) {
            DB::table('citizen_reports')->where('id', $r->id)->update(['created_at' => Carbon::parse($submitted, 'Asia/Manila')->utc()]);
        }

        return $r->fresh();
    }

    private function get200(string $url, string $role = 'super_admin'): array
    {
        return (array) $this->getJson($url, $this->h($role))->assertOk()->json('data');
    }

    // ── Overdue ─────────────────────────────────────────────────────────

    public function test_overdue_depends_on_priority_and_starts_after_the_target(): void
    {
        $t = Setting::targetDays();
        $this->assertSame(['High' => 3, 'Medium' => 7, 'Low' => 14], $t);

        foreach ([['High', 0, 0], ['High', 3, 0], ['High', 4, 1], ['High', 5, 2], ['Medium', 7, 0], ['Medium', 8, 1], ['Low', 14, 0], ['Low', 15, 1]] as [$p, $days, $late]) {
            $this->assertSame($late, $this->report(['priority' => $p], 'CEO', $days)->overdueDays($t), "$p after $days days");
        }
    }

    public function test_the_due_day_lasts_until_midnight_philippine_time(): void
    {
        $t = Setting::targetDays();
        $manila = fn (string $at) => Carbon::parse($at, 'Asia/Manila')->utc();
        // Both were assigned on Dec 1 in Manila (the first is still Nov 30 in UTC).
        foreach (['2026-12-01 00:30', '2026-12-01 23:30'] as $assigned) {
            $r = $this->report(['priority' => 'High', 'assigned_at' => $manila($assigned)], 'CEO');
            $r->forceFill(['assigned_at' => $manila($assigned)])->save();
            foreach ([['2026-12-04 23:59:59', 0], ['2026-12-05 00:00:01', 1], ['2026-12-05 23:59', 1], ['2026-12-06 08:00', 2]] as [$now, $late]) {
                $this->travelTo($manila($now));
                $this->assertSame($late, $r->fresh()->overdueDays($t), "assigned $assigned, now $now");
            }
            $this->assertSame('2026-12-04', $r->dueAt($t)->format('Y-m-d'));
        }
    }

    public function test_the_fast_count_agrees_with_the_list(): void
    {
        mt_srand(3);
        for ($i = 0; $i < 60; $i++) {
            $this->report(['priority' => ['High', 'Medium', 'Low'][$i % 3]], 'CEO', mt_rand(0, 2000) / 100);
        }
        $t = Setting::targetDays();
        $slow = R::all()->filter(fn ($r) => $r->overdueDays($t) > 0)->count();
        $this->assertGreaterThan(5, $slow);
        $this->assertSame($slow, $this->get200('/api/analytics/summary')['overdue']);
        $this->assertSame($slow, $this->get200('/api/analytics/performance')['overdue']);
    }

    public function test_only_unfinished_assigned_reports_can_be_overdue(): void
    {
        $t = Setting::targetDays();
        $this->assertSame(0, $this->report(['status' => R::STATUS_RESOLVED, 'resolved_at' => now()], 'CEO', 99)->overdueDays($t));
        $this->assertSame(0, $this->report([], null, null)->overdueDays($t));
        $this->assertSame(0, $this->report([], 'CEO', null)->overdueDays($t));
        $this->assertSame(93, $this->report(['status' => R::STATUS_IN_PROGRESS, 'priority' => 'Medium'], 'CEO', 100)->overdueDays($t));
    }

    public function test_the_clock_starts_at_assignment_and_survives_progress(): void
    {
        $r = $this->report(['status' => R::STATUS_PENDING_VALIDATION]);
        // SQLite's test schema has no 'Approved', so start from a raw status.
        $r->forceFill(['status' => 'Submitted'])->save();
        $this->assertNull($r->assigned_at);

        $assigned = $this->report([], 'CEO', 2);
        $this->travel(1)->days();
        $assigned->transitionTo(R::STATUS_IN_PROGRESS);
        $this->assertTrue($assigned->fresh()->assigned_at->equalTo(now()->subDays(3)));
    }

    public function test_changing_the_targets_changes_what_is_overdue(): void
    {
        $this->report(['priority' => 'Medium'], 'CEO', 5);
        $this->assertSame(0, $this->get200('/api/analytics/summary')['overdue']);

        $this->putJson('/api/admin/settings', ['target_days_medium' => 4], $this->h())->assertOk();
        $this->assertSame(1, $this->get200('/api/analytics/summary')['overdue']);
        foreach ([0, 366, 'x', 1.5] as $bad) {
            $this->putJson('/api/admin/settings', ['target_days_medium' => $bad], $this->h())->assertStatus(422);
        }
    }

    public function test_performance_per_office(): void
    {
        $this->report(['priority' => 'High'], 'CEO', 10);                                   // overdue
        $this->report(['priority' => 'Low'], 'CEO', 10);                                    // open, on time
        $this->report(['status' => R::STATUS_RESOLVED, 'resolved_at' => now()->subDays(8)], 'CEO', 10); // 2 days
        $this->report(['status' => R::STATUS_RESOLVED, 'resolved_at' => now()], 'CEO', 10); // 10 days, late
        $this->report(['status' => R::STATUS_RESOLVED, 'resolved_at' => now()], 'CEO', null); // not measurable
        $this->office('CENRO');
        $this->office('CPWD'); // contact only: never listed

        $d = $this->get200('/api/analytics/performance');
        $this->assertSame(['CENRO', 'CEO'], array_column($d['offices'], 'abbreviation'));
        $this->assertSame(1, $d['overdue']);
        $ceo = $d['offices'][1];
        $this->assertSame([2, 1, 3, 50], [$ceo['open'], $ceo['overdue'], $ceo['resolved'], $ceo['on_time_percent']]);
        $this->assertEquals(6.0, $ceo['average_days']);
        $this->assertNull($d['offices'][0]['average_days']);
        $this->assertNull($d['offices'][0]['on_time_percent']);
    }

    public function test_offices_only_see_their_own_figures(): void
    {
        $this->report(['priority' => 'High'], 'CEO', 10);
        $this->office('CENRO');

        $d = $this->get200('/api/analytics/performance', 'cenro');
        $this->assertSame(['CENRO'], array_column($d['offices'], 'abbreviation'));
        $this->assertSame(0, $d['overdue']);
        $this->assertSame(0, $this->get200('/api/analytics/summary', 'cenro')['overdue']);
        $this->assertSame(1, $this->get200('/api/analytics/summary', 'ceo')['overdue']);
        $this->assertSame(0, $this->get200('/api/analytics/print?from=2026-12-01&to=2026-12-31', 'cenro')['total']);
    }

    public function test_staff_lists_carry_due_dates_but_the_citizen_app_does_not(): void
    {
        $r = $this->report(['priority' => 'High', 'is_public' => true], 'CEO', 5);
        $row = $this->get200('/api/admin/citizen-reports')['data'][0];
        $this->assertSame(2, $row['overdueDays']);
        $this->assertSame('2026-12-13T23:59:59+08:00', $row['dueAt']);
        $this->assertNotNull($row['updatedAt']);

        $citizen = ['Authorization' => 'Bearer ' . $this->citizen()->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
        foreach (["/api/mobile/reports/{$r->id}", '/api/mobile/reports', '/api/mobile/reports/community'] as $url) {
            $body = $this->getJson($url, $citizen)->assertOk()->getContent();
            foreach (['dueAt', 'overdueDays', 'assignmentNote'] as $secret) {
                $this->assertStringNotContainsString($secret, $body, $url);
            }
        }
    }

    // ── Possible duplicates ─────────────────────────────────────────────

    public function test_similar_means_same_concern_nearby_and_unfinished(): void
    {
        $at  = fn (float $dLat, array $x = []) => $x + ['lat' => self::LAT + $dLat, 'lng' => self::LNG];
        $new = $this->report($at(0));
        $near = $this->report($at(0.0004));                                     // 44 m
        $same = $this->report($at(0, ['concern' => ' road repair ']));          // same spot, other spelling
        $this->report($at(0.0010));                                             // 111 m: too far
        $this->report($at(0.0001, ['concern' => 'Blocked Canal']));
        $this->report($at(0.0001, ['category' => 'Environment']));
        $this->report($at(0.0001, ['status' => R::STATUS_RESOLVED]));
        $this->report(['lat' => null, 'lng' => null]);

        $d = $this->get200("/api/admin/citizen-reports/{$new->id}/similar");
        $this->assertSame([[$same->id, 0], [$near->id, 44]], array_map(fn ($r) => [$r['id'], $r['distance_m']], $d['reports']));
        $this->assertTrue($d['has_location']);
        $this->assertSame(100, $d['radius_m']);
    }

    public function test_a_report_without_location_has_no_duplicates(): void
    {
        $a = $this->report(['lat' => null, 'lng' => null]);
        $b = $this->report(['lat' => 0, 'lng' => 0]);
        $this->report(['lat' => 0, 'lng' => 0]);
        foreach ([$a, $b] as $r) {
            $d = $this->get200("/api/admin/citizen-reports/{$r->id}/similar");
            $this->assertSame([false, []], [$d['has_location'], $d['reports']]);
        }
        $this->assertSame([], $this->get200('/api/admin/citizen-reports/duplicates'));
    }

    public function test_the_list_counts_agree_with_the_detail_view(): void
    {
        mt_srand(7);
        for ($i = 0; $i < 60; $i++) {
            $this->report(['lat' => self::LAT + mt_rand(-40, 40) / 10000, 'lng' => self::LNG + mt_rand(-40, 40) / 10000,
                'concern' => ['Road Repair', 'Blocked Canal'][$i % 2],
                'status' => [R::STATUS_PENDING_VALIDATION, R::STATUS_SUBMITTED, R::STATUS_RESOLVED][mt_rand(0, 2)]]);
        }
        $counts = $this->get200('/api/admin/citizen-reports/duplicates');
        $this->assertNotEmpty($counts);
        foreach (R::whereIn('status', R::REJECTABLE_STATUSES)->get() as $r) {
            $this->assertSame($counts[$r->id] ?? 0, $r->possibleDuplicates()->count(), "report {$r->id}");
        }
    }

    public function test_duplicates_never_reveal_another_offices_reports(): void
    {
        $at = ['lat' => self::LAT, 'lng' => self::LNG];
        $mine = $this->report($at, 'CEO', 1);
        $this->report($at, 'CENRO', 1);
        $pending = $this->report($at);

        $this->assertSame([], $this->get200("/api/admin/citizen-reports/{$mine->id}/similar", 'ceo')['reports']);
        $this->assertCount(2, $this->get200("/api/admin/citizen-reports/{$mine->id}/similar")['reports']);
        $this->getJson("/api/admin/citizen-reports/{$pending->id}/similar", $this->h('ceo'))->assertNotFound();
        $this->getJson('/api/admin/citizen-reports/duplicates', $this->h('ceo'))->assertForbidden();
        $this->getJson("/api/admin/citizen-reports/{$mine->id}/similar")->assertUnauthorized();
    }

    // ── Printable summary ───────────────────────────────────────────────

    public function test_the_printable_summary_adds_up(): void
    {
        $this->report(['created_at' => '2026-11-30 23:59:59']);
        $this->report(['created_at' => '2026-12-01 00:00:00', 'barangay' => 'Cogon']);
        $this->report(['created_at' => '2026-12-14 10:00', 'priority' => 'High'], 'CEO', 9);
        $this->report(['created_at' => '2026-12-31 23:59', 'category' => 'Environment', 'concern' => 'Illegal Dumping', 'status' => R::STATUS_RESOLVED, 'resolved_at' => now()], 'CENRO', 1);

        $d = $this->get200('/api/analytics/print?from=2026-12-01&to=2026-12-31');
        $this->assertSame([3, 1], [$d['total'], $d['overdue']]);
        foreach (['by_status', 'by_category', 'by_concern', 'by_barangay'] as $k) {
            $this->assertSame(3, array_sum(array_column($d[$k], 'count')), $k);
        }
        $this->assertSame([['name' => 'Infrastructure', 'count' => 2], ['name' => 'Environment', 'count' => 1]], $d['by_category']);
        $this->assertSame(['name' => 'Aplaya', 'count' => 2, 'resolved' => 1], $d['by_barangay'][0]);
        $this->assertSame('2026-12-01', $d['rows'][0]['date']); // Philippine day
        $this->assertCount(3, $d['rows']);
        $this->assertFalse($d['truncated']);

        $this->assertSame(1, $this->get200('/api/analytics/print?from=2026-12-01&to=2026-12-31&category=Environment')['total']);
        $this->assertSame(1, $this->get200('/api/analytics/print?from=2026-12-01&to=2026-12-31&barangay=Cogon')['total']);
        $this->assertSame(1, $this->get200('/api/analytics/print?from=2026-12-01&to=2026-12-31&status=Resolved')['total']);
    }

    public function test_the_printable_summary_is_private_and_validated(): void
    {
        $this->report(['created_at' => '2026-12-05 10:00']);
        $body = $this->getJson('/api/analytics/print?from=2026-12-01&to=2026-12-31', $this->h())->assertOk()->getContent();
        foreach (['Juan', '639170000001'] as $pii) {
            $this->assertStringNotContainsString($pii, $body);
        }
        foreach (['', '?from=2026-12-01', '?from=2026-12-31&to=2026-12-01', '?from=x&to=y', '?from=2025-01-01&to=2026-12-31',
            '?from=2026-12-01&to=2026-12-31&category=Others', '?from=2026-12-01&to=2026-12-31&barangay=Nowhere'] as $q) {
            $this->getJson('/api/analytics/print' . $q, $this->h())->assertStatus(422);
        }
        $this->getJson('/api/analytics/print?from=2026-12-01&to=2026-12-31')->assertUnauthorized();
    }

    public function test_citizens_cannot_use_the_staff_endpoints(): void
    {
        $h = ['Authorization' => 'Bearer ' . $this->citizen()->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
        foreach (['/api/analytics/performance', '/api/analytics/print?from=2026-12-01&to=2026-12-31', '/api/admin/citizen-reports/duplicates', '/api/admin/announcements'] as $url) {
            $this->assertContains($this->getJson($url, $h)->status(), [401, 403], $url);
        }
    }

    // ── Announcements ───────────────────────────────────────────────────

    public function test_announcements_reach_the_app_only_while_published(): void
    {
        $titles = fn () => array_column($this->getJson('/api/mobile/announcements')->assertOk()->json('data'), 'title');
        $id = $this->postJson('/api/admin/announcements', ['title' => 'Road works', 'body' => 'Monday'], $this->h())
            ->assertCreated()->assertJsonPath('data.isPublished', true)->json('data.id');
        $this->assertSame(['Road works'], $titles());

        $this->putJson("/api/admin/announcements/$id", ['is_published' => false], $this->h())->assertOk();
        $this->assertSame([], $titles());
        $this->assertSame([false], array_column($this->get200('/api/admin/announcements'), 'isPublished'));

        $this->travel(5)->days();
        $this->putJson("/api/admin/announcements/$id", ['is_published' => true], $this->h())->assertOk();
        $this->assertTrue(Announcement::find($id)->published_at->isSameDay(now()));

        $this->deleteJson("/api/admin/announcements/$id", [], $this->h())->assertOk();
        $this->assertSame([], $titles());
        $this->assertSame(4, AuditLog::where('action', 'announcement')->count());
    }

    public function test_announcement_rules(): void
    {
        foreach ([['title' => '', 'body' => 'x'], ['title' => 'x', 'body' => ''], ['title' => str_repeat('x', 256), 'body' => 'x'], ['title' => 'x', 'body' => str_repeat('x', 5001)]] as $bad) {
            $this->postJson('/api/admin/announcements', $bad, $this->h())->assertStatus(422);
        }
        $id = Announcement::create(['title' => 'a', 'body' => 'b', 'is_published' => true])->id;
        $this->putJson("/api/admin/announcements/$id", ['title' => ''], $this->h())->assertStatus(422);
        foreach (['ceo', 'cenro'] as $role) {
            $this->postJson('/api/admin/announcements', ['title' => 'x', 'body' => 'x'], $this->h($role))->assertForbidden();
            $this->putJson("/api/admin/announcements/$id", ['title' => 'x'], $this->h($role))->assertForbidden();
            $this->deleteJson("/api/admin/announcements/$id", [], $this->h($role))->assertForbidden();
        }
    }
}
