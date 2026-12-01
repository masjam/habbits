<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveAssignedEvaluationRequest;
use App\Models\PerformanceAssignment;
use App\Models\PerformanceEvaluation;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\PerformanceEvaluationNotification;
use App\Services\PerformanceEvaluationWorkflow;
use App\Services\PerformanceRubricService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class PerformanceEvaluationController extends Controller
{
    public function __construct(
        private readonly PerformanceEvaluationWorkflow $workflow,
        private readonly PerformanceRubricService $rubricService
    ) {}

    private function ensureFeatureEnabled()
    {
        $val = Setting::get('feature_kpi', '1');
        if ($val === '0' || $val === 'false' || $val === false) {
            return response()->json([
                'success' => false,
                'message' => 'Fitur Penilaian Kinerja (KPI) sedang dinonaktifkan.',
            ], 403);
        }

        return null;
    }

    /**
     * Daftar evaluasi KPI milik pegawai yang sudah dipublikasikan.
     */
    public function userIndex()
    {
        if ($resp = $this->ensureFeatureEnabled()) {
            return $resp;
        }

        $user = Auth::user();
        $evaluations = PerformanceEvaluation::query()
            ->with(['evaluator:id,name', 'approver:id,name'])
            ->where('user_id', $user->id)
            ->published()
            ->orderByDesc('academic_year')
            ->orderByDesc('period_label')
            ->get()
            ->map(fn (PerformanceEvaluation $e) => [
                'id'               => $e->id,
                'academic_year'    => $e->academic_year,
                'period_type'      => $e->period_type,
                'period_label'     => $e->period_label,
                'period_display'   => $this->formatPeriodDisplay($e->period_type, (string) $e->period_label, (string) $e->academic_year),
                'category'         => $e->category,
                'rubric_version'   => $e->rubric_version,
                'indicator_scores' => $e->indicator_scores ?? [],
                'aspect_scores'    => $e->aspect_scores ?? [],
                'final_score'      => (float) $e->final_score,
                'predicate'        => $e->predicate,
                'notes'            => $e->notes,
                'evaluator_name'   => $e->evaluator?->name ?? 'Pimpinan',
                'approver_name'    => $e->approver?->name ?? 'Kepala Sekolah',
                'approved_at'      => ($e->approved_at ?? $e->published_at)?->locale('id')->isoFormat('D MMMM Y'),
                'published_at'     => $e->published_at?->locale('id')->isoFormat('D MMMM Y'),
            ])
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Data evaluasi KPI berhasil diambil.',
            'data' => [
                'evaluations'  => $evaluations,
                'rubric'       => $this->rubricService->getRubric(),
                'userCategory' => $user->evaluationCategory(),
            ],
        ]);
    }

    /**
     * Daftar tugas penilaian KPI untuk penilai delegasi aktif.
     */
    public function assignedIndex()
    {
        if ($resp = $this->ensureFeatureEnabled()) {
            return $resp;
        }

        $user = Auth::user();
        $assignments = PerformanceAssignment::active()
            ->where('assessor_id', $user->id)
            ->with(['employee:id,name,nip,divisi,evaluation_category', 'assignedBy:id,name'])
            ->orderByDesc('academic_year')
            ->orderByDesc('period_label')
            ->get();

        $employeeIds = $assignments->pluck('employee_id')->unique()->values();
        $evaluations = PerformanceEvaluation::query()
            ->whereIn('user_id', $employeeIds->isEmpty() ? [0] : $employeeIds)
            ->with(['approver:id,name'])
            ->get()
            ->keyBy(fn (PerformanceEvaluation $e) => "{$e->user_id}|{$e->academic_year}|{$e->period_type}|{$e->period_label}");

        $tasks = $assignments->map(function (PerformanceAssignment $a) use ($evaluations) {
            $key = "{$a->employee_id}|{$a->academic_year}|{$a->period_type}|{$a->period_label}";
            $eval = $evaluations->get($key);

            return [
                'assignment_id' => $a->id,
                'academic_year' => $a->academic_year,
                'period_type'   => $a->period_type,
                'period_label'  => $a->period_label,
                'note'          => $a->note,
                'assigned_by'   => $a->assignedBy?->name ?? 'Kepala Sekolah',
                'employee'      => [
                    'id'       => $a->employee->id,
                    'name'     => $a->employee->name,
                    'nip'      => $a->employee->nip,
                    'divisi'   => $a->employee->divisi,
                    'category' => $eval?->category ?? $a->employee->evaluationCategory(),
                ],
                'evaluation' => $eval ? [
                    'id'               => $eval->id,
                    'category'         => $eval->category,
                    'indicator_scores' => $eval->indicator_scores ?? [],
                    'aspect_scores'    => $eval->aspect_scores ?? [],
                    'final_score'      => (float) $eval->final_score,
                    'predicate'        => $eval->predicate,
                    'notes'            => $eval->notes,
                    'revision_note'    => $eval->revision_note,
                    'status'           => $eval->status,
                    'submitted_at'     => $eval->submitted_at?->timezone('Asia/Jakarta')->format('d M Y H:i'),
                    'approver_name'    => $eval->approver?->name,
                    'approved_at'      => $eval->approved_at?->timezone('Asia/Jakarta')->format('d M Y H:i'),
                ] : null,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'message' => 'Daftar tugas penilaian KPI berhasil diambil.',
            'data' => [
                'tasks'  => $tasks,
                'rubric' => $this->rubricService->getRubric(),
            ],
        ]);
    }

    /**
     * Simpan draft penilaian KPI oleh penilai delegasi.
     */
    public function saveDraft(SaveAssignedEvaluationRequest $request)
    {
        if ($resp = $this->ensureFeatureEnabled()) {
            return $resp;
        }

        $user = Auth::user();
        $target = User::findOrFail($request->integer('user_id'));

        Gate::authorize('evaluateAssigned', [
            PerformanceEvaluation::class,
            $target,
            $request->string('academic_year')->toString(),
            $request->string('period_type')->toString(),
            $request->string('period_label')->toString(),
        ]);

        $assignment = PerformanceAssignment::active()
            ->where('assessor_id', $user->id)
            ->where('employee_id', $target->id)
            ->forPeriod(
                $request->string('academic_year')->toString(),
                $request->string('period_type')->toString(),
                $request->string('period_label')->toString()
            )
            ->firstOrFail();

        $draft = $this->workflow->saveDraft($user, $target, $request->validated(), $assignment);

        return response()->json([
            'success' => true,
            'message' => "Draft penilaian {$target->name} berhasil disimpan.",
            'data'    => $draft,
        ]);
    }

    /**
     * Submit penilaian KPI ke Kepala Sekolah.
     */
    public function submit(SaveAssignedEvaluationRequest $request)
    {
        if ($resp = $this->ensureFeatureEnabled()) {
            return $resp;
        }

        $user = Auth::user();
        $target = User::findOrFail($request->integer('user_id'));

        Gate::authorize('evaluateAssigned', [
            PerformanceEvaluation::class,
            $target,
            $request->string('academic_year')->toString(),
            $request->string('period_type')->toString(),
            $request->string('period_label')->toString(),
        ]);

        $assignment = PerformanceAssignment::active()
            ->where('assessor_id', $user->id)
            ->where('employee_id', $target->id)
            ->forPeriod(
                $request->string('academic_year')->toString(),
                $request->string('period_type')->toString(),
                $request->string('period_label')->toString()
            )
            ->firstOrFail();

        $draft = $this->workflow->saveDraft($user, $target, $request->validated(), $assignment);
        $submitted = $this->workflow->submit($draft, $user, $request->validated());

        $approvers = User::role('kepala_sekolah')->get();
        if ($approvers->isEmpty() && config('performance_indicators.allow_superadmin_fallback', true)) {
            $approvers = User::role('superadmin')->get();
        }

        foreach ($approvers as $approver) {
            $approver->notify(new PerformanceEvaluationNotification(
                'evaluation_submitted',
                'Pengajuan Penilaian KPI Baru',
                "{$user->name} mengajukan penilaian KPI untuk {$target->name}.",
                route('admin.performance.approvals.index'),
                ['evaluation_id' => $submitted->id]
            ));
        }

        return response()->json([
            'success' => true,
            'message' => "Penilaian {$target->name} berhasil diajukan ke Kepala Sekolah.",
            'data'    => $submitted,
        ]);
    }

    private function formatPeriodDisplay(string $periodType, string $periodLabel, string $academicYear): string
    {
        if ($periodType === 'semester_1') {
            return "Semester 1 ({$academicYear})";
        }
        if ($periodType === 'semester_2') {
            return "Semester 2 ({$academicYear})";
        }
        if (preg_match('/^(\d{4})-(\d{2})$/', $periodLabel, $m)) {
            return Carbon::createFromDate((int) $m[1], (int) $m[2], 1)->locale('id')->isoFormat('MMMM Y');
        }
        return $periodLabel;
    }
}
