<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\TeacherJournal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class TeacherJournalController extends Controller
{
    private function ensureFeatureEnabled()
    {
        $featureJurnal = Setting::get('feature_jurnal', 'true');
        if ($featureJurnal === 'false' || $featureJurnal === '0') {
            return response()->json([
                'success' => false,
                'message' => 'Fitur Jurnal Harian dinonaktifkan.',
            ], 403);
        }

        return null;
    }

    public function index(Request $request)
    {
        if ($resp = $this->ensureFeatureEnabled()) {
            return $resp;
        }

        $user = Auth::user();
        if ($user->hasRole(['superadmin', 'admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Admin dan Superadmin tidak diizinkan mengisi jurnal.',
            ], 403);
        }

        $query = TeacherJournal::query()->with('user:id,name,nip,divisi');
        if (!$user->hasRole(['kepala_sekolah'])) {
            $query->where('user_id', $user->id);
        }

        $perPage = min(50, max(1, (int) $request->query('per_page', 10)));
        $journals = $query->orderBy('date', 'desc')->paginate($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Data jurnal harian berhasil diambil.',
            'data'    => $journals,
        ]);
    }

    public function show(TeacherJournal $teacherJournal)
    {
        if ($resp = $this->ensureFeatureEnabled()) {
            return $resp;
        }

        $user = Auth::user();
        if (!$user->hasRole(['kepala_sekolah', 'admin', 'superadmin']) && $teacherJournal->user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses ke jurnal ini.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'message' => 'Detail jurnal berhasil diambil.',
            'data'    => $teacherJournal->load('user:id,name,nip,divisi'),
        ]);
    }

    public function store(Request $request)
    {
        if ($resp = $this->ensureFeatureEnabled()) {
            return $resp;
        }

        $user = Auth::user();
        if ($user->hasRole(['superadmin', 'admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Admin dan Superadmin tidak diizinkan mengisi jurnal.',
            ], 403);
        }

        $validated = $this->validateJournal($request);
        $validated['user_id'] = $user->id;

        if ($request->hasFile('photo')) {
            $validated['photo'] = $request->file('photo')->store('journals', 'private');
        }

        $journal = TeacherJournal::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Jurnal berhasil disimpan.',
            'data'    => $journal,
        ], 201);
    }

    public function update(Request $request, TeacherJournal $teacherJournal)
    {
        $user = Auth::user();
        if ($user->hasRole(['superadmin', 'admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Admin dan Superadmin tidak diizinkan mengubah jurnal.',
            ], 403);
        }

        if (!$user->hasRole(['kepala_sekolah']) && $teacherJournal->user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk mengubah jurnal ini.',
            ], 403);
        }

        $validated = $this->validateJournal($request);

        if ($request->hasFile('photo')) {
            $this->deleteJournalPhoto($teacherJournal->photo);
            $validated['photo'] = $request->file('photo')->store('journals', 'private');
        }

        $teacherJournal->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Jurnal berhasil diperbarui.',
            'data'    => $teacherJournal->fresh(),
        ]);
    }

    public function destroy(TeacherJournal $teacherJournal)
    {
        $user = Auth::user();
        if ($user->hasRole(['superadmin', 'admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Admin dan Superadmin tidak diizinkan menghapus jurnal.',
            ], 403);
        }

        if (!$user->hasRole(['kepala_sekolah']) && $teacherJournal->user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk menghapus jurnal ini.',
            ], 403);
        }

        $this->deleteJournalPhoto($teacherJournal->photo);
        $teacherJournal->delete();

        return response()->json([
            'success' => true,
            'message' => 'Jurnal berhasil dihapus.',
        ]);
    }

    private function validateJournal(Request $request): array
    {
        $validated = $request->validate([
            'date'            => 'required|date',
            'class_name'      => 'nullable|string|max:255',
            'subject'         => 'nullable|string|max:255',
            'theme'           => 'nullable|string|max:255',
            'meeting_number'  => 'nullable|string|max:255',
            'period'          => 'nullable|string|max:255',
            'time_start'      => 'required|date_format:H:i',
            'time_end'        => 'required|date_format:H:i',
            'material'        => 'required|string',
            'notes'           => 'nullable|string',
            'photo'           => 'nullable|image|max:2048',
            'student_present' => 'nullable|integer|min:0',
            'student_sick'    => 'nullable|integer|min:0',
            'student_leave'   => 'nullable|integer|min:0',
            'student_absent'  => 'nullable|integer|min:0',
        ]);

        $validated['student_present'] = $validated['student_present'] ?? 0;
        $validated['student_sick'] = $validated['student_sick'] ?? 0;
        $validated['student_leave'] = $validated['student_leave'] ?? 0;
        $validated['student_absent'] = $validated['student_absent'] ?? 0;

        return $validated;
    }

    private function deleteJournalPhoto(?string $photo): void
    {
        if (!$photo) {
            return;
        }
        if (Storage::disk('private')->exists($photo)) {
            Storage::disk('private')->delete($photo);
        } elseif (Storage::disk('public')->exists($photo)) {
            Storage::disk('public')->delete($photo);
        }
    }
}
