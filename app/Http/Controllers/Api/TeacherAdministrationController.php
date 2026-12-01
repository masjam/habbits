<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\TeacherAdministration;
use App\Services\AcademicYearService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TeacherAdministrationController extends Controller
{
    public function __construct(
        protected AcademicYearService $academicYearService
    ) {}

    private function ensureFeatureEnabled()
    {
        $featureEnabled = Setting::get('feature_administrasi_guru', '1');
        if ($featureEnabled === '0' || $featureEnabled === 'false') {
            return response()->json([
                'success' => false,
                'message' => 'Fitur Administrasi Guru saat ini sedang dinonaktifkan oleh administrator.',
            ], 403);
        }

        return null;
    }

    /**
     * Daftar berkas administrasi guru beserta statistik & checklist kelengkapan.
     */
    public function index(Request $request)
    {
        if ($resp = $this->ensureFeatureEnabled()) {
            return $resp;
        }

        $user = Auth::user();
        $currentAcademicYear = $this->academicYearService->getActiveYear();
        $currentSemester = $this->academicYearService->getActiveSemester();

        $selectedYear = $request->input('academic_year', $currentAcademicYear);
        $selectedSemester = $request->input('semester', $currentSemester);
        $selectedCategory = $request->input('category');
        $selectedStatus = $request->input('status');

        $query = TeacherAdministration::query()
            ->where('user_id', $user->id)
            ->with(['reviewer:id,name'])
            ->latest();

        if ($selectedYear && $selectedYear !== 'all') {
            $query->where('academic_year', $selectedYear);
        }
        if ($selectedSemester && $selectedSemester !== 'all') {
            $query->where('semester', $selectedSemester);
        }
        if ($selectedCategory && $selectedCategory !== 'all') {
            $query->where('category', $selectedCategory);
        }
        if ($selectedStatus && $selectedStatus !== 'all') {
            $query->where('status', $selectedStatus);
        }

        $documents = $query->paginate(min(50, max(1, (int) $request->query('per_page', 15))));

        $periodDocs = TeacherAdministration::where('user_id', $user->id)
            ->when($selectedYear && $selectedYear !== 'all', fn($q) => $q->where('academic_year', $selectedYear))
            ->when($selectedSemester && $selectedSemester !== 'all', fn($q) => $q->where('semester', $selectedSemester))
            ->get();

        $mandatoryCategories = ['modul_ajar', 'prota', 'promes', 'atp_cp', 'kktp', 'kisi_soal', 'buku_nilai'];
        $uploadedCategories = $periodDocs->pluck('category')->unique()->toArray();

        return response()->json([
            'success' => true,
            'message' => 'Data administrasi guru berhasil diambil.',
            'data' => [
                'documents'           => $documents,
                'filters'             => [
                    'academic_year' => $selectedYear,
                    'semester'      => $selectedSemester,
                    'category'      => $selectedCategory,
                    'status'        => $selectedStatus,
                ],
                'categories'          => TeacherAdministration::CATEGORIES,
                'yearsList'           => $this->academicYearService->getAcademicYears(),
                'archivedYears'       => $this->academicYearService->getArchivedYears(),
                'isYearArchived'      => $this->academicYearService->isArchived($selectedYear),
                'currentAcademicYear' => $currentAcademicYear,
                'currentSemester'     => $currentSemester,
                'stats'               => [
                    'total'    => $periodDocs->count(),
                    'approved' => $periodDocs->where('status', 'disetujui')->count(),
                    'pending'  => $periodDocs->where('status', 'menunggu_verifikasi')->count(),
                    'revision' => $periodDocs->where('status', 'perlu_revisi')->count(),
                ],
                'checklistProgress'   => [
                    'total_mandatory' => count($mandatoryCategories),
                    'completed_count' => count(array_intersect($mandatoryCategories, $uploadedCategories)),
                ],
            ],
        ]);
    }

    /**
     * Unggah berkas administrasi guru baru.
     */
    public function store(Request $request)
    {
        if ($resp = $this->ensureFeatureEnabled()) {
            return $resp;
        }

        if ($this->academicYearService->isArchived($request->academic_year)) {
            return response()->json([
                'success' => false,
                'message' => "Tahun ajaran {$request->academic_year} telah diarsipkan dan berstatus hanya-baca (read-only).",
            ], 422);
        }

        $request->validate([
            'academic_year' => 'required|string|max:20',
            'semester'      => 'required|in:ganjil,genap',
            'month'         => 'nullable|string|max:30',
            'grade_level'   => 'nullable|string|max:50',
            'subject'       => 'nullable|string|max:100',
            'category'      => 'required|string|max:50',
            'title'         => 'required|string|max:255',
            'description'   => 'nullable|string|max:1000',
            'file'          => 'required|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,zip,rar|max:5120',
        ]);

        $user = Auth::user();
        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());
        $fileName = sprintf(
            '%s_%s_%s_%s_%s.%s',
            $request->category,
            Str::slug($user->name),
            $request->semester,
            time(),
            Str::random(4),
            $extension
        );
        $folder = sprintf('%s/%s/%s', Str::slug($request->academic_year), $request->semester, $user->id);
        $storedPath = $file->storeAs($folder, $fileName, 'administrasi_guru');

        $record = TeacherAdministration::create([
            'user_id'        => $user->id,
            'academic_year'  => $request->academic_year,
            'semester'       => $request->semester,
            'month'          => $request->month,
            'grade_level'    => $request->grade_level,
            'subject'        => $request->subject,
            'category'       => $request->category,
            'title'          => $request->title,
            'description'    => $request->description,
            'file_path'      => $storedPath,
            'file_name'      => $file->getClientOriginalName(),
            'file_extension' => $extension,
            'file_size'      => $file->getSize(),
            'status'         => 'menunggu_verifikasi',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Berkas administrasi guru berhasil diunggah.',
            'data'    => $record,
        ], 201);
    }

    /**
     * Perbarui data atau unggah berkas revisi administrasi guru.
     */
    public function update(Request $request, TeacherAdministration $teacherAdministration)
    {
        $user = Auth::user();
        if ($teacherAdministration->user_id !== $user->id && !$user->hasAnyRole(['superadmin', 'admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak untuk mengubah berkas ini.',
            ], 403);
        }

        if ($this->academicYearService->isArchived($teacherAdministration->academic_year)) {
            return response()->json([
                'success' => false,
                'message' => "Berkas pada tahun ajaran {$teacherAdministration->academic_year} telah diarsipkan dan berstatus hanya-baca (read-only).",
            ], 422);
        }

        $request->validate([
            'grade_level' => 'nullable|string|max:50',
            'month'       => 'nullable|string|max:30',
            'subject'     => 'nullable|string|max:100',
            'category'    => 'required|string|max:50',
            'title'       => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'file'        => 'nullable|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,zip,rar|max:25600',
        ]);

        $updateData = $request->only(['grade_level', 'month', 'subject', 'category', 'title', 'description']);

        if ($request->hasFile('file')) {
            if (Storage::disk('administrasi_guru')->exists($teacherAdministration->file_path)) {
                Storage::disk('administrasi_guru')->delete($teacherAdministration->file_path);
            }

            $file = $request->file('file');
            $extension = strtolower($file->getClientOriginalExtension());
            $fileName = sprintf(
                '%s_%s_%s_%s_%s.%s',
                $request->category,
                Str::slug($user->name),
                $teacherAdministration->semester,
                time(),
                Str::random(4),
                $extension
            );
            $folder = sprintf('%s/%s/%s', Str::slug($teacherAdministration->academic_year), $teacherAdministration->semester, $user->id);
            $storedPath = $file->storeAs($folder, $fileName, 'administrasi_guru');

            $updateData['file_path'] = $storedPath;
            $updateData['file_name'] = $file->getClientOriginalName();
            $updateData['file_extension'] = $extension;
            $updateData['file_size'] = $file->getSize();
            $updateData['status'] = 'menunggu_verifikasi';
        }

        $teacherAdministration->update($updateData);

        return response()->json([
            'success' => true,
            'message' => 'Berkas administrasi guru berhasil diperbarui.',
            'data'    => $teacherAdministration->fresh(),
        ]);
    }

    /**
     * Hapus berkas administrasi guru.
     */
    public function destroy(TeacherAdministration $teacherAdministration)
    {
        $user = Auth::user();
        if ($teacherAdministration->user_id !== $user->id && !$user->hasAnyRole(['superadmin', 'admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak untuk menghapus berkas ini.',
            ], 403);
        }

        if ($this->academicYearService->isArchived($teacherAdministration->academic_year)) {
            return response()->json([
                'success' => false,
                'message' => "Berkas pada tahun ajaran {$teacherAdministration->academic_year} telah diarsipkan dan tidak dapat dihapus.",
            ], 422);
        }

        if (Storage::disk('administrasi_guru')->exists($teacherAdministration->file_path)) {
            Storage::disk('administrasi_guru')->delete($teacherAdministration->file_path);
        }

        $teacherAdministration->delete();

        return response()->json([
            'success' => true,
            'message' => 'Berkas administrasi guru berhasil dihapus.',
        ]);
    }
}
