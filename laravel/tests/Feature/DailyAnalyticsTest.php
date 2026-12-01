<?php

namespace Tests\Feature;

use App\Models\Citizen;
use App\Models\CitizenReport;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * GET /api/analytics/daily and the Philippine-time day/week/month boundaries.
 *
 *   php artisan test --filter=DailyAnalyticsTest
 */
class DailyAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Tuesday 2026-12-01, 02:00 in Manila — still Monday Nov 30 in UTC.
        $this->travelTo(Carbon::parse('2026-12-01 02:00', 'Asia/Manila')->utc());
    }

    private function headersFor(string $role): array
    {
        $user = User::firstOrCreate(['email' => "$role@example.test"], [
            'name' => $role, 'password_hash' => Hash::make('correct-horse'), 'role' => $role, 'is_active' => true,
        ]);

        return ['Authorization' => 'Bearer ' . $user->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function citizen(string $phone, string $manila, bool $active = true): Citizen
    {
        $c = Citizen::create(['full_name' => 'Juan', 'phone' => $phone, 'barangay' => 'Aplaya', 'pin_hash' => '123456', 'is_active' => $active]);
        DB::table('citizens')->where('id', $c->id)->update(['created_at' => Carbon::parse($manila, 'Asia/Manila')->utc()]);

        return $c;
    }

    private function report(string $concern, string $manila): void
    {
        $citizen = Citizen::first() ?? $this->citizen('639170000001', '2026-01-01 12:00');
        $r = CitizenReport::createWithReferenceNumber([
            'citizen_id' => $citizen->id, 'category' => 'Infrastructure', 'concern' => $concern,
            'barangay' => 'Aplaya', 'status' => CitizenReport::STATUS_PENDING_VALIDATION,
        ]);
        DB::table('citizen_reports')->where('id', $r->id)->update(['created_at' => Carbon::parse($manila, 'Asia/Manila')->utc()]);
    }

    private function daily(string $query = ''): array
    {
        return $this->getJson('/api/analytics/daily' . $query, $this->headersFor('super_admin'))->assertOk()->json('data');
    }

    public function test_days_are_philippine_days_not_utc_days(): void
    {
        $this->report('Pothole', '2026-11-30 23:59:59');
        $this->report('Pothole', '2026-12-01 00:00:00');
        $this->report('Pothole', '2026-12-01 01:30:00');

        $data = $this->daily('?days=2');

        $this->assertSame(['2026-11-30', '2026-12-01'], array_column($data['days'], 'date'));
        $this->assertSame([1, 2], array_column($data['days'], 'total'));
        $this->assertSame(2, $data['totals']['reports_today']);
        $this->assertSame(1, $data['totals']['reports_yesterday']);
    }

    public function test_most_frequent_report_per_day_including_ties_and_empty_days(): void
    {
        foreach (['Pothole', 'Pothole', 'Flooding'] as $c) {
            $this->report($c, '2026-11-28 10:00');
        }
        foreach (['Pothole', 'Flooding'] as $c) {
            $this->report($c, '2026-11-30 10:00');
        }

        $days = array_column($this->daily('?from=2026-11-28&to=2026-11-30')['days'], null, 'date');

        $this->assertSame([['concern' => 'Pothole', 'count' => 2]], $days['2026-11-28']['most_frequent']);
        $this->assertSame([], $days['2026-11-29']['most_frequent']);
        $this->assertSame(0, $days['2026-11-29']['total']);
        $this->assertSame(['Flooding', 'Pothole'], array_column($days['2026-11-30']['most_frequent'], 'concern'));
    }

    public function test_totals_cover_everything_but_range_figures_only_the_range(): void
    {
        $this->citizen('639170000001', '2026-01-05 12:00');
        $this->citizen('639170000002', '2026-11-30 12:00', active: false);
        $this->report('Old', '2026-02-01 10:00');
        $this->report('Pothole', '2026-11-30 10:00');
        $this->report('Pothole', '2026-11-30 11:00');

        $data = $this->daily('?days=4');
        $t = $data['totals'];

        $this->assertSame(3, $t['reports']);
        $this->assertSame(2, $t['reports_in_range']);
        $this->assertEquals(0.5, $t['average_per_day']);
        $this->assertSame([2, 1, 1, 3], [$t['citizens'], $t['active_citizens'], $t['staff'], $t['users']]);
        $this->assertSame(1, $t['new_citizens_in_range']);
        $this->assertSame(['date' => '2026-11-30', 'total' => 2], $data['busiest_day']);
        $this->assertSame([['concern' => 'Pothole', 'count' => 2]], $data['top_concerns']);
    }

    public function test_empty_database_and_default_range(): void
    {
        $data = $this->daily();

        $this->assertCount(30, $data['days']);
        $this->assertSame('2026-12-01', $data['range']['to']);
        $this->assertNull($data['busiest_day']);
        $this->assertSame([], $data['most_frequent']);
    }

    public function test_numeric_concern_text_does_not_break_the_ranking(): void
    {
        $this->report('911', '2026-11-30 10:00');

        $this->assertSame([['concern' => '911', 'count' => 1]], $this->daily('?days=3')['top_concerns']);
    }

    public function test_invalid_ranges_are_refused(): void
    {
        $h = $this->headersFor('super_admin');
        foreach (['?days=0', '?days=367', '?days=abc', '?from=01/02/2026', '?from=2026-11-30&to=2026-11-01',
            '?from=2025-01-01&to=2026-11-30', '?from=2027-01-01'] as $q) {
            $this->getJson('/api/analytics/daily' . $q, $h)->assertStatus(422);
        }
        // Today in Manila is valid although UTC is still on the day before.
        $this->getJson('/api/analytics/daily?from=2026-12-01&to=2026-12-01', $h)->assertOk();
    }

    public function test_only_the_super_admin_may_read_it(): void
    {
        $this->getJson('/api/analytics/daily')->assertUnauthorized();
        foreach (['ceo', 'cenro'] as $role) {
            $this->getJson('/api/analytics/daily', $this->headersFor($role))->assertForbidden();
        }
    }

    public function test_weekly_and_monthly_trends_use_philippine_boundaries(): void
    {
        $this->report('Pothole', '2026-11-30 23:00'); // November
        $this->report('Pothole', '2026-12-01 01:00'); // December in Manila, November in UTC

        $data = $this->getJson('/api/analytics', $this->headersFor('super_admin'))->assertOk()->json('data');

        $this->assertSame('Dec 2026', end($data['monthly_trend']['labels']));
        $this->assertSame([1, 1], array_slice($data['monthly_trend']['data'], -2));
        $this->assertSame(2, end($data['weekly_trend']['data'])); // Mon Nov 30 – Sun Dec 6
    }
}
