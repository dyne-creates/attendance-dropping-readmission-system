<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Guardian;
use App\Services\AttendanceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class StudentController extends Controller
{
    public function dashboard(Request $request, AttendanceService $attendanceService): View
    {
        $student = $request->user()->student;
        $guardians = $student?->guardians()->orderBy('guardian_id')->get() ?? collect();
        $guardian = $guardians->first(
            fn (Guardian $guardian): bool => filled($guardian->email)
        ) ?? $guardians->first();
        $needsStudentOnboarding = $student !== null && (
            blank($student->honorifics)
            || $guardian === null
            || blank($guardian->full_name)
            || blank($guardian->relationship)
            || blank($guardian->email)
            || blank($guardian->phone_number)
        );

        $enrollments = $student === null
            ? collect()
            : $student->enrollments()
                ->with([
                    'course.schoolYear',
                    'course.schedules',
                    'droppingTransactions.readmissionRequests',
                    'attendanceRecords' => function (HasMany $query): void {
                        $query->orderBy('session_date');
                    },
                ])
                ->withCount([
                    'attendanceRecords',
                    'attendanceRecords as present_count' => function (Builder $query): void {
                        $query->where('status', 'present');
                    },
                    'attendanceRecords as absent_count' => function (Builder $query): void {
                        $query->where('status', 'absent');
                    },
                    'attendanceRecords as late_count' => function (Builder $query): void {
                        $query->where('status', 'late');
                    },
                    'attendanceRecords as excused_count' => function (Builder $query): void {
                        $query->where('status', 'excused');
                    },
                ])
                ->get();

        foreach ($enrollments as $enrollment) {
            $drops = $enrollment->droppingTransactions
                ->sortByDesc('drop_id')
                ->values();

            foreach ($drops as $drop) {
                $drop->setRelation('readmissionRequest', $drop->readmissionRequests->last());
            }

            $latestDrop = $drops->first();

            $enrollment->setAttribute('drop_count', $drops->count());
            $enrollment->setAttribute('drop_history', $drops);
            $enrollment->setAttribute('latest_drop', $latestDrop);
            $absenceHours = $attendanceService->calculateAbsenceHours(
                $enrollment->course,
                $enrollment->attendanceRecords->whereIn('status', ['absent', 'late']),
            );
            $dropCycleAbsenceHours = $attendanceService->calculateDropCycleAbsenceHours($enrollment);
            $dropCycleAbsenceCount = $attendanceService->calculateDropCycleAbsenceCount($enrollment);
            $consecutiveAbsences = $attendanceService->calculateConsecutiveAbsenceCount($enrollment);
            $maximumAbsenceHours = $attendanceService->maximumAllowableAbsenceHours($enrollment->course);
            $enrollment->setAttribute(
                'overall_score',
                $attendanceService->calculateOverallScore($enrollment->course, $absenceHours)
            );
            $accumulatedDropThresholdAbsences = AttendanceService::ACCUMULATED_DROP_THRESHOLD_ABSENCES;
            $consecutiveDropThresholdAbsences = AttendanceService::CONSECUTIVE_DROP_THRESHOLD_ABSENCES;
            $isDropEligible = $attendanceService->isDropEligible($dropCycleAbsenceCount, $consecutiveAbsences);
            $dropProgress = max(
                $dropCycleAbsenceCount / $accumulatedDropThresholdAbsences,
                $consecutiveAbsences / $consecutiveDropThresholdAbsences,
            );
            $absenceWarning = $absenceHours >= $maximumAbsenceHours
                ? 'limit_reached'
                : ($isDropEligible
                    ? 'drop_eligible'
                    : ($dropProgress >= 0.8 ? 'approaching_limit' : null));

            $enrollment->setAttribute('absence_hours', $absenceHours);
            $enrollment->setAttribute('drop_cycle_absence_hours', $dropCycleAbsenceHours);
            $enrollment->setAttribute('drop_cycle_absence_count', $dropCycleAbsenceCount);
            $enrollment->setAttribute('consecutive_absences', $consecutiveAbsences);
            $enrollment->setAttribute('maximum_absence_hours', $maximumAbsenceHours);
            $enrollment->setAttribute('accumulated_drop_threshold_absences', $accumulatedDropThresholdAbsences);
            $enrollment->setAttribute('consecutive_drop_threshold_absences', $consecutiveDropThresholdAbsences);
            $enrollment->setAttribute('absence_warning', $absenceWarning);
        }

        return view('student.dashboard', compact('student', 'enrollments', 'guardian', 'needsStudentOnboarding'));
    }

    public function storeGuardianEmail(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $student = $request->user()->student;
        abort_unless($student !== null, 404);

        $guardianWithEmail = $student->guardians()
            ->whereNotNull('email')
            ->where('email', '<>', '')
            ->exists();

        if ($guardianWithEmail) {
            return redirect()->route('student.dashboard')
                ->with('info', 'A parent or guardian email is already on file.');
        }

        try {
            $guardian = $student->guardians()->orderBy('guardian_id')->first();

            if ($guardian === null) {
                $student->guardians()->create(['email' => $validated['email']]);
            } else {
                $guardian->update(['email' => $validated['email']]);
            }

            return redirect()->route('student.dashboard')
                ->with('success', 'Parent or guardian email saved to your profile.');
        } catch (\Throwable $exception) {
            report($exception);

            return back()->with('error', 'Failed to save parent or guardian email. Please try again.');
        }
    }

    public function storeHonorifics(Request $request): RedirectResponse
    {
        if ($request->user()->policy_accepted_at === null) {
            return redirect()->route('student.dashboard')
                ->with('error', 'Accept the attendance and readmission policy before continuing.');
        }

        $validated = $request->validate([
            'honorifics' => ['required', 'in:Mr.,Ms.,Mx.,Other'],
            'guardian_full_name' => ['required', 'string', 'max:150'],
            'guardian_relationship' => ['required', 'string', 'max:50'],
            'guardian_email' => ['required', 'email', 'max:255'],
            'guardian_phone_number' => ['required', 'string', 'max:20'],
        ]);

        $student = $request->user()->student;
        abort_unless($student !== null, 404);

        DB::transaction(function () use ($student, $validated): void {
            $student->update(['honorifics' => $validated['honorifics']]);

            $guardian = $student->guardians()
                ->where('email', $validated['guardian_email'])
                ->first() ?? $student->guardians()->orderBy('guardian_id')->first();
            $guardianData = [
                'full_name' => $validated['guardian_full_name'],
                'relationship' => $validated['guardian_relationship'],
                'email' => $validated['guardian_email'],
                'phone_number' => $validated['guardian_phone_number'],
                'is_verified' => false,
                'verification_method' => null,
                'verified_at' => null,
            ];

            if ($guardian === null) {
                $student->guardians()->create($guardianData);

                return;
            }

            $guardian->update($guardianData);
        });

        return redirect()->route('student.dashboard')
            ->with('success', 'Your honorific and parent or guardian information have been saved.');
    }

    public function mail(Request $request): View
    {
        $student = $request->user()->student;

        $requests = $student === null
            ? collect()
            : DB::table('readmission_requests')
                ->join('dropping_transactions', 'readmission_requests.drop_id', '=', 'dropping_transactions.drop_id')
                ->join('enrollments', 'dropping_transactions.enrollment_id', '=', 'enrollments.enrollment_id')
                ->join('courses', 'enrollments.course_id', '=', 'courses.course_id')
                ->where('enrollments.student_id', $student->student_id)
                ->select(
                    'readmission_requests.readmission_id',
                    'readmission_requests.attempt_number',
                    'readmission_requests.reason_code',
                    'readmission_requests.reason_details',
                    'readmission_requests.rejection_reason',
                    'readmission_requests.status',
                    'readmission_requests.outcome',
                    'readmission_requests.excused_from',
                    'readmission_requests.excused_through',
                    'readmission_requests.excused_hours_deducted',
                    'readmission_requests.created_at',
                    'readmission_requests.processed_date',
                    'courses.subject_code',
                    'courses.course_name',
                    'courses.section'
                )
                ->orderByDesc('readmission_requests.readmission_id')
                ->get();

        return view('student.mail', compact('requests'));
    }
}
