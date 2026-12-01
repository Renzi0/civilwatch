<?php

namespace App\Http\Controllers;

use App\Models\CitizenReport;
use App\Models\GovernmentOffice;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Overdue tracking, possible duplicates and the printable summary. Everything
 * is limited to what the signed-in staff user may see (scopeVisibleTo).
 */
class MonitoringController extends Controller
{
    private const MAX_DAYS = 366;
    private const MAX_ROWS = 1000;

    // ── Overdue / office performance ────────────────────────────────────

    // GET /api/analytics/performance
    public function performance(Request $request): JsonResponse
    {
        $targets = Setting::targetDays();
        $reports = CitizenReport::query()->visibleTo($request->user())
            ->whereNotNull('assigned_office_id')
            ->get(['id', 'status', 'priority', 'assigned_office_id', 'assigned_at', 'resolved_at']);

        return response()->json(['success' => true, 'data' => [
            'targets' => $targets,
            'overdue' => $reports->filter(fn ($r) => $r->overdueDays($targets) > 0)->count(),
            'offices' => $this->officeRows($reports, $targets, $request),
        ]]);
    }

    /** One row per office with a staff login that the user may see. */
    private function officeRows(Collection $reports, array $targets, Request $request): array
    {
        $own = CitizenReport::officeAbbreviationFor($request->user());

        return GovernmentOffice::whereIn('abbreviation', $own ? [$own] : CitizenReport::OFFICE_ROLES)
            ->orderBy('abbreviation')
            ->get()
            ->map(function ($office) use ($reports, $targets) {
                $mine = $reports->where('assigned_office_id', $office->id);
                $open = $mine->whereIn('status', CitizenReport::OFFICE_OPEN_STATUSES);
                // Only reports whose working time is known can be measured.
                $done = $mine->where('status', CitizenReport::STATUS_RESOLVED)
                    ->filter(fn ($r) => $r->assigned_at && $r->resolved_at && $r->resolved_at->gte($r->assigned_at));
                $late = $done->filter(fn ($r) => $r->resolved_at->gt($r->dueAt($targets)));

                return [
                    'abbreviation' => $office->abbreviation,
                    'name'         => $office->name,
                    'open'         => $open->count(),
                    'overdue'      => $open->filter(fn ($r) => $r->overdueDays($targets) > 0)->count(),
                    'resolved'     => $mine->where('status', CitizenReport::STATUS_RESOLVED)->count(),
                    'average_days' => $done->isEmpty() ? null
                        : round($done->avg(fn ($r) => $r->assigned_at->diffInSeconds($r->resolved_at) / 86400), 1),
                    'on_time_percent' => $done->isEmpty() ? null
                        : (int) round(($done->count() - $late->count()) / $done->count() * 100),
                ];
            })->all();
    }

    // ── Possible duplicates ─────────────────────────────────────────────

    // GET /api/admin/citizen-reports/{id}/similar
    public function similar(Request $request, int $id): JsonResponse
    {
        $report = CitizenReport::query()->visibleTo($request->user())->findOrFail($id);

        return response()->json(['success' => true, 'data' => [
            'radius_m'     => CitizenReport::DUPLICATE_RADIUS_M,
            'has_location' => $report->hasLocation(),
            'reports'      => $report->possibleDuplicates()
                ->filter(fn ($m) => $this->maySee($request, $m['report']))
                ->take(10)
                ->map(fn ($m) => [
                    'id'              => $m['report']->id,
                    'referenceNumber' => $m['report']->reference_number,
                    'issue'           => $m['report']->concern,
                    'barangay'        => $m['report']->barangay,
                    'status'          => $m['report']->status,
                    'submittedAt'     => $m['report']->created_at?->toIso8601String(),
                    'distance_m'      => $m['distance'],
                ])->values(),
        ]]);
    }

    /** Office staff never learn about other offices' reports. */
    private function maySee(Request $request, CitizenReport $report): bool
    {
        $own = CitizenReport::officeAbbreviationFor($request->user());

        return $own === null || $report->assignedOffice?->abbreviation === $own;
    }

    // GET /api/admin/citizen-reports/duplicates — { report id: how many } for
    // the reports still waiting for validation (super admin).
    public function duplicates(Request $request): JsonResponse
    {
        $open = CitizenReport::query()
            ->whereNotIn('status', [CitizenReport::STATUS_RESOLVED, CitizenReport::STATUS_REJECTED])
            ->whereNotNull('lat')->whereNotNull('lng')
            ->get(['id', 'status', 'concern', 'category', 'lat', 'lng'])
            ->filter(fn ($r) => $r->hasLocation());

        // Sort into squares about 110 m wide, so each report is only compared
        // with its own square and the eight around it.
        $cell  = fn (float $v) => (int) floor($v * 1000);
        $grid  = [];
        foreach ($open as $r) {
            $grid[$cell($r->lat) . ':' . $cell($r->lng)][] = $r;
        }

        $counts = [];
        foreach ($open->whereIn('status', CitizenReport::REJECTABLE_STATUSES) as $r) {
            $n = 0;
            for ($y = -1; $y <= 1; $y++) {
                for ($x = -1; $x <= 1; $x++) {
                    foreach ($grid[($cell($r->lat) + $y) . ':' . ($cell($r->lng) + $x)] ?? [] as $other) {
                        $n += $other->id !== $r->id && $r->isSimilarTo($other) ? 1 : 0;
                    }
                }
            }
            if ($n > 0) {
                $counts[$r->id] = $n;
            }
        }

        return response()->json(['success' => true, 'data' => (object) $counts]);
    }

    // ── Printable summary ───────────────────────────────────────────────

    // GET /api/analytics/print?from=&to=&category=&barangay=&status=
    // Submitted in the period. Never contains the reporters' details.
    public function printable(Request $request): JsonResponse
    {
        $request->validate([
            'from'     => 'required|date_format:Y-m-d',
            'to'       => 'required|date_format:Y-m-d|after_or_equal:from',
            'category' => ['nullable', Rule::in(CitizenReport::CATEGORIES)],
            'barangay' => ['nullable', Rule::in(CitizenReport::BARANGAYS)],
            'status'   => ['nullable', Rule::in(CitizenReport::STATUS_ORDER)],
        ]);

        $tz   = config('app.report_timezone', 'Asia/Manila');
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $request->input('from'), $tz);
        $to   = CarbonImmutable::createFromFormat('!Y-m-d', $request->input('to'), $tz);
        if ((int) round($from->diffInDays($to)) + 1 > self::MAX_DAYS) {
            return response()->json(['success' => false, 'message' => 'Choose a period of at most ' . self::MAX_DAYS . ' days.'], 422);
        }

        $query = CitizenReport::query()->visibleTo($request->user())
            ->where('created_at', '>=', $from->utc())
            ->where('created_at', '<', $to->addDay()->utc());
        foreach (['category', 'barangay', 'status'] as $field) {
            $query->when($request->filled($field), fn ($q) => $q->where($field, $request->input($field)));
        }
        $reports = $query->with('assignedOffice')->orderBy('created_at')->orderBy('id')->get();
        $targets = Setting::targetDays();
        $day     = fn ($d) => $d?->copy()->timezone($tz)->format('Y-m-d');

        return response()->json(['success' => true, 'data' => [
            'from'         => $request->input('from'),
            'to'           => $request->input('to'),
            'generated_at' => now()->toIso8601String(),
            'generated_by' => $request->user()->name,
            'office'       => CitizenReport::officeAbbreviationFor($request->user()),
            'targets'      => $targets,
            'total'        => $reports->count(),
            'overdue'      => $reports->filter(fn ($r) => $r->overdueDays($targets) > 0)->count(),
            'by_status'    => $this->counts($reports, 'status', CitizenReport::STATUS_ORDER),
            'by_category'  => $this->counts($reports, 'category', CitizenReport::CATEGORIES),
            'by_concern'   => $this->counts($reports, 'concern'),
            'by_barangay'  => $reports->groupBy('barangay')->map(fn ($g, $name) => [
                'name'     => (string) $name,
                'count'    => $g->count(),
                'resolved' => $g->where('status', CitizenReport::STATUS_RESOLVED)->count(),
            ])->sortBy([['count', 'desc'], ['name', 'asc']])->values(),
            'offices'      => $this->officeRows($reports, $targets, $request),
            'truncated'    => $reports->count() > self::MAX_ROWS,
            'rows'         => $reports->take(self::MAX_ROWS)->map(fn ($r) => [
                'reference' => $r->reference_number,
                'date'      => $day($r->created_at),
                'category'  => $r->category,
                'concern'   => $r->concern,
                'barangay'  => $r->barangay,
                'priority'  => $r->priority,
                'status'    => $r->status,
                'office'    => $r->assignedOffice?->abbreviation,
                'due'       => $day($r->dueAt($targets)),
                'resolved'  => $day($r->resolved_at),
                'overdue'   => $r->overdueDays($targets),
            ])->values(),
        ]]);
    }

    /** [{name, count}] — in a fixed order, or most frequent first. */
    private function counts(Collection $reports, string $column, ?array $order = null): array
    {
        $n = $reports->countBy($column);
        if ($order !== null) {
            return array_map(fn ($name) => ['name' => $name, 'count' => $n[$name] ?? 0], $order);
        }

        return $n->map(fn ($count, $name) => ['name' => (string) $name, 'count' => $count])
            ->sortBy([['count', 'desc'], ['name', 'asc']])->values()->all();
    }
}
