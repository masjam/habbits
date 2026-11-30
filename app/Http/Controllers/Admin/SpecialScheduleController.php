<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SpecialSchedule;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class SpecialScheduleController extends Controller
{
    public function index()
    {
        $schedules = SpecialSchedule::with('users:id,name,nip,divisi')
            ->orderBy('start_date', 'desc')
            ->get();

        $employees = User::whereIn('id', User::getNonAdminUserIds())
            ->orderBy('name')
            ->get(['id', 'name', 'nip', 'divisi']);

        return Inertia::render('Admin/SpecialSchedules/Index', [
            'schedules' => $schedules,
            'employees' => $employees,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $this->validateSchedule($request);
        $userIds = $validated['user_ids'] ?? [];
        unset($validated['user_ids']);

        DB::transaction(function () use ($validated, $userIds) {
            $schedule = SpecialSchedule::create($validated);
            $schedule->users()->sync(($validated['target_type'] ?? 'all') === 'selected' ? $userIds : []);
        });
        SpecialSchedule::clearCache();

        return redirect()->back()->with('success', 'Jadwal khusus berhasil ditambahkan.');
    }

    public function update(Request $request, SpecialSchedule $specialSchedule)
    {
        $validated = $this->validateSchedule($request);
        $userIds = $validated['user_ids'] ?? [];
        unset($validated['user_ids']);

        DB::transaction(function () use ($specialSchedule, $validated, $userIds) {
            $specialSchedule->update($validated);
            $specialSchedule->users()->sync(($validated['target_type'] ?? 'all') === 'selected' ? $userIds : []);
        });
        SpecialSchedule::clearCache();

        return redirect()->back()->with('success', 'Jadwal khusus berhasil diperbarui.');
    }

    private function validateSchedule(Request $request): array
    {
        foreach (['time_in', 'time_out', 'piket_time_in', 'piket_time_out'] as $field) {
            if ($request->filled($field) && strlen($request->input($field)) > 5) {
                $request->merge([$field => substr($request->input($field), 0, 5)]);
            }
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'time_in' => 'required|date_format:H:i',
            'time_out' => 'required|date_format:H:i',
            'piket_time_in' => 'nullable|date_format:H:i',
            'piket_time_out' => 'nullable|date_format:H:i',
            'late_tolerance' => 'nullable|integer|min:0',
            'latitude' => 'nullable|string',
            'longitude' => 'nullable|string',
            'radius' => 'nullable|integer|min:10',
            'is_active' => 'boolean',
            'target_type' => 'nullable|in:all,selected',
            'user_ids' => 'nullable|array',
            'user_ids.*' => 'integer|exists:users,id',
        ]);

        $validated['target_type'] = $validated['target_type'] ?? 'all';

        return $validated;
    }

    public function destroy(SpecialSchedule $specialSchedule)
    {
        $specialSchedule->delete();
        return redirect()->back()->with('success', 'Jadwal khusus berhasil dihapus.');
    }
}
