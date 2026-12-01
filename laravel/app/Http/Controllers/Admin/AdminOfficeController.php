<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CitizenReport;
use App\Models\GovernmentOffice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminOfficeController extends Controller
{
    /**
     * Only offices that have a staff login role can work on reports (see
     * CitizenReport::OFFICE_ROLES: ceo → CEO, cenro → CENRO). A report
     * assigned to any other office could never be progressed, so the list
     * (used by the Assign Office page) and assigning are limited to them.
     * Other offices can be added as contacts; letting one work on reports
     * needs a matching role in users.role + OFFICE_ROLES.
     */
    private function staffedAbbreviations(): array
    {
        return array_values(CitizenReport::OFFICE_ROLES);
    }

    public function index(Request $request): JsonResponse
    {
        // Settings page: every office, with what it needs to manage them.
        if ($request->boolean('all') && $request->user()->isSuperAdmin()) {
            $offices = GovernmentOffice::orderBy('name')->get()->map(fn ($o) => $o->toApiArray() + [
                'handlesValue' => $o->handles,
                'isActive'     => $o->is_active,
                'isStaffed'    => $o->isStaffed(),
                'openReports'  => $this->openReports($o),
            ]);

            return response()->json(['success' => true, 'data' => $offices]);
        }

        $offices = GovernmentOffice::where('is_active', true)
            ->whereIn('abbreviation', $this->staffedAbbreviations())
            ->orderBy('name')
            ->get()
            ->map(fn($o) => $o->toApiArray());

        return response()->json(['success' => true, 'data' => $offices]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'         => 'required|string|max:255',
            'abbreviation' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/', Rule::unique('government_offices', 'abbreviation')],
            'phone'        => 'nullable|string|max:30',
            'email'        => 'nullable|email|max:191',
            'address'      => 'nullable|string|max:500',
            'handles'      => ['required', Rule::in(['Infrastructure', 'Environment', 'Both'])],
        ]);

        $office = GovernmentOffice::create($validated);
        AuditLog::record('office', "Added office {$office->abbreviation}");

        return response()->json([
            'success' => true,
            'message' => 'Office created.',
            'data'    => $office->toApiArray(),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $office = GovernmentOffice::findOrFail($id);

        $validated = $request->validate([
            'name'         => 'sometimes|string|max:255',
            'abbreviation' => ['sometimes', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/', Rule::unique('government_offices', 'abbreviation')->ignore($id)],
            'phone'        => 'nullable|string|max:30',
            'email'        => 'nullable|email|max:191',
            'address'      => 'nullable|string|max:500',
            'handles'      => ['sometimes', Rule::in(['Infrastructure', 'Environment', 'Both'])],
            'is_active'    => 'boolean',
        ]);

        // The code ties a staffed office to its login role and its reports.
        if ($office->isStaffed() && isset($validated['abbreviation']) && $validated['abbreviation'] !== $office->abbreviation) {
            return response()->json(['success' => false, 'message' => 'The code of an office with a staff login cannot be changed.'], 422);
        }
        // …and no other office may take that code over.
        if (! $office->isStaffed() && in_array($validated['abbreviation'] ?? null, $this->staffedAbbreviations(), true)) {
            return response()->json(['success' => false, 'message' => 'That code belongs to an office with a staff login.'], 422);
        }
        if (($validated['is_active'] ?? true) === false && ($refusal = $this->refuseDeactivation($office))) {
            return $refusal;
        }

        $office->update($validated);
        AuditLog::record('office', "Changed office {$office->abbreviation}"
            . (array_key_exists('is_active', $validated) ? ($office->is_active ? ' (active)' : ' (inactive)') : ''));

        return response()->json([
            'success' => true,
            'message' => 'Office updated.',
            'data'    => $office->fresh()->toApiArray(),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $office = GovernmentOffice::findOrFail($id);
        if ($refusal = $this->refuseDeactivation($office)) {
            return $refusal;
        }
        $office->update(['is_active' => false]); // soft deactivate
        AuditLog::record('office', "Deactivated office {$office->abbreviation}");

        return response()->json(['success' => true, 'message' => 'Office deactivated.']);
    }

    private function openReports(GovernmentOffice $office): int
    {
        return $office->reports()
            ->whereIn('status', [CitizenReport::STATUS_ASSIGNED, CitizenReport::STATUS_IN_PROGRESS])
            ->count();
    }

    private function refuseDeactivation(GovernmentOffice $office): ?JsonResponse
    {
        $open = $this->openReports($office);

        return $open === 0 ? null : response()->json([
            'success' => false,
            'message' => "{$office->abbreviation} still has {$open} unresolved report" . ($open === 1 ? '' : 's') . '. Resolve them first.',
        ], 422);
    }
}
