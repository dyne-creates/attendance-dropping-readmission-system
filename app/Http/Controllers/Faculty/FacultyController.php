<?php

namespace App\Http\Controllers\Faculty;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\DroppingTransaction;
use App\Models\Enrollment;
use App\Models\FacultyMember;
use App\Models\Notification;
use App\Models\ReadmissionRequest;
use App\Services\AttendanceImportService;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

class FacultyController extends Controller
{
    public function __construct(
        public AttendanceService $attendanceService
    ) {}

    /**
     * Show the faculty dashboard with student attendance checking tools.
     */
    public function dashboard(Request $request): View
    {
        $user = $request->user();

        /** @var FacultyMember $faculty */
        $faculty = $user->facultyMember ?? FacultyMember::firstOrCreate(
            ['user_id' => $user->user_id],
            [
                'full_name' => $user->name,
                'department' => 'School of Information Technology',
                'suppress_schedule_warnings' => false,
            ]
        );

        $courses = Course::with(['schoolYear', 'schedules'])
            ->withCount('enrollments')
            ->where('faculty_id', $faculty->faculty_id)
            ->where('is_archived', false)
            ->get();

        $selectedCourseId = $request->query('course_id');
        $course = $courses->firstWhere('course_id', (int) $selectedCourseId) ?? $courses->first();

        $selectedDate = $request->query('date', now()->toDateString());
        $activeTab = $request->query('tab', 'meeting');
        if ($activeTab === 'check') {
            $activeTab = 'meeting';
        }

        $enrollmentRows = collect();
        $isOnSchedule = true;
        $canCheckAttendance = false;
        $scheduleDay = Carbon::parse($selectedDate)->format('D');
        $scheduledDays = $course?->schedules->pluck('day_of_week')->unique()->values()->all() ?? [];
        $findAdjacentScheduledDate = static function (int $direction) use ($selectedDate, $scheduledDays): string {
            $date = Carbon::parse($selectedDate);

            if ($scheduledDays === []) {
                return $date->addDays($direction)->toDateString();
            }

            for ($dayOffset = 1; $dayOffset <= 7; $dayOffset++) {
                $candidateDate = $date->copy()->addDays($dayOffset * $direction);

                if (in_array($candidateDate->format('D'), $scheduledDays, true)) {
                    return $candidateDate->toDateString();
                }
            }

            return $date->addDays($direction)->toDateString();
        };
        $prevDate = $findAdjacentScheduledDate(-1);
        $nextDate = $findAdjacentScheduledDate(1);
        $calendarMonth = Carbon::parse($selectedDate)->startOfMonth();
        $findFirstScheduledDateInMonth = static function (Carbon $month) use ($scheduledDays): string {
            $monthStart = $month->copy()->startOfMonth();

            if ($scheduledDays === []) {
                return $monthStart->toDateString();
            }

            $monthEnd = $monthStart->copy()->endOfMonth();
            for ($date = $monthStart->copy(); $date->lte($monthEnd); $date->addDay()) {
                if (in_array($date->format('D'), $scheduledDays, true)) {
                    return $date->toDateString();
                }
            }

            return $monthStart->toDateString();
        };
        $previousCalendarDate = $findFirstScheduledDateInMonth($calendarMonth->copy()->subMonth());
        $nextCalendarDate = $findFirstScheduledDateInMonth($calendarMonth->copy()->addMonth());
        $calendarGridStart = $calendarMonth->copy()->startOfWeek(Carbon::SUNDAY);
        $calendarGridEnd = $calendarMonth->copy()->endOfMonth()->endOfWeek(Carbon::SATURDAY);
        $monthGridDates = collect(CarbonPeriod::create($calendarGridStart, $calendarGridEnd))
            ->map(function (Carbon $date) use ($calendarMonth, $scheduledDays, $selectedDate): array {
                $dateString = $date->toDateString();

                return [
                    'date' => $dateString,
                    'label' => $date->format('j'),
                    'full_label' => $date->format('l, F j, Y'),
                    'is_in_month' => $date->format('Y-m') === $calendarMonth->format('Y-m'),
                    'is_scheduled' => in_array($date->format('D'), $scheduledDays, true),
                    'is_selected' => $dateString === $selectedDate,
                    'is_today' => $date->isToday(),
                ];
            });
        $courseStats = [
            'total_students' => 0,
            'sessions_count' => 0,
            'dropped_count' => 0,
            'attendance_rate' => 0,
        ];
        $sessionHistory = collect();
        $gridDates = collect();
        $meetingHoursByKey = collect();
        $sessionHours = 1.5;
        $slotsForDay = collect();
        $selectedSchedule = null;
        $isSelectedDateCancelled = false;
        $weekStart = Carbon::parse($selectedDate)->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY);
        $previousWeekDate = Carbon::parse($selectedDate)->subWeek()->toDateString();
        $nextWeekDate = Carbon::parse($selectedDate)->addWeek()->toDateString();
        $weeklySchedule = collect();

        if ($course) {
            $weeklyCancelledOccurrenceKeys = DB::table('course_schedule_cancellations')
                ->whereIn('schedule_id', $course->schedules->pluck('schedule_id'))
                ->whereBetween('session_date', [$weekStart->toDateString(), $weekEnd->toDateString()])
                ->get(['schedule_id', 'session_date'])
                ->mapWithKeys(fn (object $cancellation): array => [
                    Carbon::parse($cancellation->session_date)->toDateString().'|'.$cancellation->schedule_id => true,
                ]);

            $weeklySchedule = collect(CarbonPeriod::create($weekStart->copy(), $weekEnd->copy()))
                ->map(function (Carbon $date) use ($course, $weeklyCancelledOccurrenceKeys, $selectedDate): array {
                    $dateString = $date->toDateString();
                    $slots = $course->schedules
                        ->filter(fn (CourseSchedule $schedule): bool => $schedule->day_of_week === $date->format('D'))
                        ->sortBy('start_time')
                        ->map(fn (CourseSchedule $schedule): array => [
                            'schedule_id' => $schedule->schedule_id,
                            'start_time' => $schedule->start_time,
                            'end_time' => $schedule->end_time,
                            'room' => $schedule->room,
                            'is_cancelled' => $weeklyCancelledOccurrenceKeys->has($dateString.'|'.$schedule->schedule_id),
                        ])
                        ->values();

                    return [
                        'date' => $dateString,
                        'day_name' => $date->format('l'),
                        'day_short' => $date->format('D'),
                        'date_label' => $date->format('j'),
                        'is_selected' => $dateString === $selectedDate,
                        'is_today' => $date->isToday(),
                        'is_scheduled' => $slots->isNotEmpty(),
                        'slots' => $slots,
                    ];
                });

            $isOnSchedule = $this->attendanceService->isDateOnSchedule($course, $selectedDate);

            // Find all schedule slots that fall on the selected day of week
            $slotsForDay = $course->schedules->filter(
                fn (mixed $s): bool => $s->day_of_week === $scheduleDay
            )->values();
            $cancelledScheduleIds = DB::table('course_schedule_cancellations')
                ->whereIn('schedule_id', $slotsForDay->pluck('schedule_id'))
                ->whereDate('session_date', $selectedDate)
                ->pluck('schedule_id');
            $isSelectedDateCancelled = $slotsForDay->isNotEmpty()
                && $slotsForDay->every(fn (CourseSchedule $schedule): bool => $cancelledScheduleIds->contains($schedule->schedule_id));
            $slotsForDay = $slotsForDay
                ->reject(fn (CourseSchedule $schedule): bool => $cancelledScheduleIds->contains($schedule->schedule_id))
                ->values();

            // Determine the active slot: prefer query param, otherwise first for the day
            $selectedScheduleId = (int) $request->query('schedule_id', 0);
            $selectedSchedule = $slotsForDay->firstWhere('schedule_id', $selectedScheduleId)
                ?? $slotsForDay->first();
            $canCheckAttendance = $selectedSchedule !== null;

            $sessionHours = ($selectedSchedule && $selectedSchedule->start_time && $selectedSchedule->end_time)
                ? round(
                    Carbon::parse($selectedSchedule->start_time)->diffInMinutes(Carbon::parse($selectedSchedule->end_time)) / 60.0,
                    2
                )
                : $this->attendanceService->calculateSessionHours($course, $selectedDate, $selectedSchedule?->schedule_id);

            // Load enrollments with student and attendance records
            $enrollments = Enrollment::with([
                'student.user',
                'attendanceRecords',
                'latestDroppingTransaction.latestProcessedReadmissionRequest',
                'droppingTransactions.readmissionRequests',
            ])
                ->withCount('droppingTransactions')
                ->where('course_id', $course->course_id)
                ->get();

            $maximumAbsenceHours = $this->attendanceService->maximumAllowableAbsenceHours($course);
            $totalPresences = 0;
            $totalRecordedEntries = 0;
            $droppedCount = 0;

            foreach ($enrollments as $enrollment) {
                $absentHours = $this->attendanceService->calculateStudentAbsenceHours($enrollment);
                $dropCycleAbsenceHours = $this->attendanceService->calculateDropCycleAbsenceHours($enrollment);
                $dropCycleAbsenceCount = $this->attendanceService->calculateDropCycleAbsenceCount($enrollment);
                $consecutiveAbsences = $this->attendanceService->calculateConsecutiveAbsenceCount($enrollment);
                $isDropEligible = $this->attendanceService->isDropEligible($dropCycleAbsenceCount, $consecutiveAbsences);
                if ($enrollment->status === 'dropped') {
                    $droppedCount++;
                }

                $presences = $enrollment->attendanceRecords->where('status', 'present')->count();
                $lates = $enrollment->attendanceRecords->where('status', 'late')->count();
                $absences = $enrollment->attendanceRecords->where('status', 'absent')->count();
                $excusedCount = $enrollment->attendanceRecords->where('status', 'excused')->count();
                $entriesCount = $enrollment->attendanceRecords->count();

                $totalPresences += $presences;
                $totalRecordedEntries += $entriesCount;

                $recordsForSelectedDate = $enrollment->attendanceRecords
                    ->filter(fn (AttendanceRecord $record): bool => Carbon::parse($record->session_date)->isSameDay($selectedDate));
                $todayRecord = $selectedSchedule
                    ? $recordsForSelectedDate->first(fn (AttendanceRecord $record): bool => $record->schedule_id === $selectedSchedule->schedule_id)
                        ?? $recordsForSelectedDate->first(fn (AttendanceRecord $record): bool => $record->schedule_id === null)
                    : $recordsForSelectedDate->first(fn (AttendanceRecord $record): bool => $record->schedule_id === null)
                        ?? $recordsForSelectedDate->first();

                $overallScore = $this->attendanceService->calculateOverallScore($course, $absentHours);
                $latestOsaDecision = $enrollment->latestDroppingTransaction?->latestProcessedReadmissionRequest;
                $osaStatus = match ($latestOsaDecision?->outcome) {
                    ReadmissionRequest::OUTCOME_EXCUSED => 'Excused',
                    ReadmissionRequest::OUTCOME_NOT_EXCUSED => 'Not excused',
                    ReadmissionRequest::OUTCOME_REJECTED => 'Rejected',
                    default => $enrollment->status === 'dropped' ? 'Dropped' : null,
                };
                $osaStatusClass = match ($osaStatus) {
                    'Excused' => 'badge-success',
                    'Not excused' => 'badge-warning',
                    'Rejected', 'Dropped' => 'badge-danger',
                    default => null,
                };
                $dropHistory = $enrollment->droppingTransactions
                    ->sortBy('drop_id')
                    ->values()
                    ->map(function (DroppingTransaction $drop): array {
                        $requests = $drop->readmissionRequests;
                        $decision = $requests->whereNotNull('outcome')
                            ->sortByDesc('attempt_number')
                            ->first();
                        $latestRequest = $requests->sortByDesc('attempt_number')->first();
                        $status = match ($decision?->outcome) {
                            ReadmissionRequest::OUTCOME_EXCUSED => 'Excused',
                            ReadmissionRequest::OUTCOME_NOT_EXCUSED => 'Not excused',
                            ReadmissionRequest::OUTCOME_REJECTED => 'Rejected',
                            ReadmissionRequest::OUTCOME_APPROVED => 'Approved',
                            default => match ($latestRequest?->status) {
                                'pending' => 'Pending',
                                'approved' => 'Approved',
                                default => 'Awaiting student request',
                            },
                        };

                        return [
                            'sequence' => $drop->sequence_in_cycle,
                            'status' => $status,
                            'application_status' => match ($latestRequest?->status) {
                                'pending' => 'Submitted · Pending OSA review',
                                'approved' => 'Reviewed · Approved',
                                'rejected' => match ($latestRequest->outcome) {
                                    ReadmissionRequest::OUTCOME_EXCUSED => 'Reviewed · Excused',
                                    ReadmissionRequest::OUTCOME_NOT_EXCUSED => 'Reviewed · Not excused',
                                    ReadmissionRequest::OUTCOME_REJECTED => 'Reviewed · Rejected',
                                    default => 'Reviewed · Rejected',
                                },
                                default => 'Not applied',
                            },
                            'attempt' => $latestRequest?->attempt_number,
                            'applied_at' => $latestRequest?->created_at?->format('M j, Y, g:i A'),
                            'reason' => $latestRequest
                                ? ReadmissionRequest::reasonLabel($latestRequest->reason_code)
                                : null,
                            'reason_details' => $latestRequest?->reason_details,
                            'date' => $drop->drop_date?->format('M j, Y'),
                            'absence_hours' => (float) $drop->absence_hours_at_drop,
                            'type' => $drop->drop_type,
                            'status_class' => match ($status) {
                                'Excused', 'Approved' => 'badge-success',
                                'Not excused', 'Pending', 'Awaiting student request' => 'badge-warning',
                                'Rejected' => 'badge-danger',
                                default => 'badge-neutral',
                            },
                        ];
                    });
                $unexcusedDropCount = $dropHistory->where('status', 'Not excused')->count();
                $canRecordAttendance = $enrollment->canRecordAttendance();

                // Key records by "date|scheduleId" so the overall grid can distinguish multi-slot days
                $recordsByDate = $enrollment->attendanceRecords
                    ->keyBy(fn (AttendanceRecord $r): string => Carbon::parse($r->session_date)->toDateString().'|'.($r->schedule_id ?? ''))
                    ->map(fn (AttendanceRecord $r): array => [
                        'attendance_id' => $r->attendance_id,
                        'status' => $r->status,
                        'hours_absent' => $r->hours_absent,
                        'remarks' => $r->remarks,
                        'is_out_of_schedule' => (bool) $r->is_out_of_schedule,
                        'schedule_id' => $r->schedule_id,
                    ]);

                $enrollmentRows->push([
                    'enrollment' => $enrollment,
                    'student' => $enrollment->student,
                    'drop_count' => $enrollment->dropping_transactions_count,
                    'unexcused_drop_count' => $unexcusedDropCount,
                    'status' => $enrollment->status,
                    'can_record_attendance' => $canRecordAttendance,
                    'osa_status' => $osaStatus,
                    'osa_status_class' => $osaStatusClass,
                    'drop_history' => $dropHistory,
                    'absent_hours' => $absentHours,
                    'drop_cycle_absence_hours' => $dropCycleAbsenceHours,
                    'drop_cycle_absence_count' => $dropCycleAbsenceCount,
                    'consecutive_absences' => $consecutiveAbsences,
                    'maximum_absence_hours' => $maximumAbsenceHours,
                    'accumulated_drop_threshold_absences' => AttendanceService::ACCUMULATED_DROP_THRESHOLD_ABSENCES,
                    'consecutive_drop_threshold_absences' => AttendanceService::CONSECUTIVE_DROP_THRESHOLD_ABSENCES,
                    'absence_percentage' => $this->attendanceService->calculateAbsencePercentage($course, $absentHours),
                    'maximum_absence_percentage' => $this->attendanceService->maximumAllowableAbsencePercentage(),
                    'is_drop_eligible' => $canRecordAttendance && $isDropEligible,
                    'is_permanent_drop_eligible' => $canRecordAttendance && $absentHours >= $maximumAbsenceHours,
                    'presences' => $presences,
                    'lates' => $lates,
                    'absences' => $absences,
                    'excused' => $excusedCount,
                    'total_sessions' => $entriesCount,
                    'overall_score' => $overallScore,
                    'today_status' => $todayRecord?->status,
                    'today_hours_absent' => $todayRecord?->hours_absent ?? $sessionHours,
                    'today_remarks' => $todayRecord?->remarks,
                    'today_record_id' => $todayRecord?->attendance_id,
                    'records_by_date' => $recordsByDate,
                ]);
            }

            // Calculate distinct session dates recorded
            $enrollmentIds = $enrollments->pluck('enrollment_id');
            $distinctDates = AttendanceRecord::whereIn('enrollment_id', $enrollmentIds)
                ->select('session_date', 'is_out_of_schedule')
                ->distinct()
                ->orderBy('session_date', 'asc')
                ->get();

            $dateStrings = $distinctDates->pluck('session_date')
                ->map(fn ($d) => Carbon::parse($d)->toDateString())
                ->unique();

            $cancelledOccurrenceKeys = DB::table('course_schedule_cancellations')
                ->whereIn('schedule_id', $course->schedules->pluck('schedule_id'))
                ->get(['schedule_id', 'session_date'])
                ->mapWithKeys(fn (object $cancellation): array => [
                    Carbon::parse($cancellation->session_date)->toDateString().'|'.$cancellation->schedule_id => true,
                ]);

            if (! $dateStrings->contains($selectedDate)) {
                $selectedDaySlots = $course->schedules
                    ->filter(fn (CourseSchedule $schedule): bool => $schedule->day_of_week === Carbon::parse($selectedDate)->format('D'));
                $allSelectedDaySlotsCancelled = $selectedDaySlots->isNotEmpty()
                    && $selectedDaySlots->every(fn (CourseSchedule $schedule): bool => $cancelledOccurrenceKeys->has($selectedDate.'|'.$schedule->schedule_id));

                if (! $allSelectedDaySlotsCancelled) {
                    $dateStrings->push($selectedDate);
                }
            }

            $gridDates = $dateStrings->sort()->values()->flatMap(function (string $dateStr) use ($selectedDate, $course, $enrollments, $cancelledOccurrenceKeys): Collection {
                $carbon = Carbon::parse($dateStr);
                $scheduledSlots = $course->schedules
                    ->filter(fn (CourseSchedule $schedule): bool => $schedule->day_of_week === $carbon->format('D')
                        && ! $cancelledOccurrenceKeys->has($dateStr.'|'.$schedule->schedule_id));
                $recordedScheduleIds = $enrollments
                    ->flatMap(fn (Enrollment $enrollment) => $enrollment->attendanceRecords
                        ->filter(fn (AttendanceRecord $record): bool => Carbon::parse($record->session_date)->toDateString() === $dateStr)
                        ->filter(fn (AttendanceRecord $record): bool => $record->schedule_id === null
                            || ! $cancelledOccurrenceKeys->has($dateStr.'|'.$record->schedule_id))
                        ->pluck('schedule_id'))
                    ->map(fn ($scheduleId) => $scheduleId === null ? null : (int) $scheduleId)
                    ->unique()
                    ->values();
                $scheduleIds = $scheduledSlots->pluck('schedule_id')
                    ->merge($recordedScheduleIds->filter(fn ($scheduleId): bool => $scheduleId !== null))
                    ->map(fn ($scheduleId): int => (int) $scheduleId)
                    ->unique()
                    ->values();

                if ($recordedScheduleIds->contains(null) || $scheduleIds->isEmpty()) {
                    $scheduleIds->push(null);
                }

                return $scheduleIds->map(function (?int $scheduleId) use ($carbon, $course, $dateStr, $selectedDate, $scheduledSlots): array {
                    $schedule = $course->schedules->firstWhere('schedule_id', $scheduleId);
                    $scheduleLabel = $schedule
                        ? Carbon::parse($schedule->start_time)->format('g:i A').' – '.Carbon::parse($schedule->end_time)->format('g:i A')
                        : null;
                    $sessionHours = $schedule
                        ? round(Carbon::parse($schedule->start_time)->diffInMinutes(Carbon::parse($schedule->end_time)) / 60.0, 2)
                        : $this->attendanceService->calculateSessionHours($course, $dateStr, $scheduleId);

                    return [
                        'date' => $dateStr,
                        'column_key' => $dateStr.'|'.($scheduleId ?? ''),
                        'schedule_id' => $scheduleId,
                        'schedule_label' => $scheduleLabel,
                        'session_hours' => $sessionHours,
                        'header_label' => $carbon->format('n/j/y'),
                        'full_label' => $carbon->format('M j, Y'),
                        'is_selected' => $dateStr === $selectedDate,
                        'is_today' => $carbon->isToday(),
                        'is_on_schedule' => $this->attendanceService->isDateOnSchedule($course, $dateStr),
                        'can_record_attendance' => $scheduledSlots->isNotEmpty()
                            && ($scheduleId === null || $scheduledSlots->contains('schedule_id', $scheduleId)),
                    ];
                });
            });
            $meetingHoursByKey = $gridDates->mapWithKeys(
                fn (array $meeting): array => [$meeting['column_key'] => $meeting['session_hours']],
            );

            foreach ($distinctDates->sortByDesc('session_date') as $dateItem) {
                $sessionDate = Carbon::parse($dateItem->session_date)->toDateString();
                $recordsForDate = AttendanceRecord::whereIn('enrollment_id', $enrollmentIds)
                    ->whereDate('session_date', $sessionDate)
                    ->get();

                $sessionHistory->push([
                    'session_date' => $sessionDate,
                    'day_of_week' => Carbon::parse($sessionDate)->format('l, M j, Y'),
                    'is_out_of_schedule' => (bool) $dateItem->is_out_of_schedule,
                    'present_count' => $recordsForDate->where('status', 'present')->count(),
                    'late_count' => $recordsForDate->where('status', 'late')->count(),
                    'absent_count' => $recordsForDate->where('status', 'absent')->count(),
                    'excused_count' => $recordsForDate->where('status', 'excused')->count(),
                    'total' => $recordsForDate->count(),
                ]);
            }

            $overallRate = $totalRecordedEntries > 0
                ? round(($totalPresences / $totalRecordedEntries) * 100, 1)
                : 100.0;

            $courseStats = [
                'total_students' => $enrollments->count(),
                'sessions_count' => $distinctDates->count(),
                'dropped_count' => $droppedCount,
                'attendance_rate' => $overallRate,
            ];
        }

        return view('faculty.dashboard', [
            'faculty' => $faculty,
            'courses' => $courses,
            'selectedCourse' => $course,
            'selectedDate' => $selectedDate,
            'sessionHours' => $sessionHours,
            'scheduleDay' => $scheduleDay,
            'scheduledDays' => $scheduledDays,
            'isOnSchedule' => $isOnSchedule,
            'enrollmentRows' => $enrollmentRows,
            'courseStats' => $courseStats,
            'sessionHistory' => $sessionHistory,
            'gridDates' => $gridDates,
            'meetingHoursByKey' => $meetingHoursByKey,
            'activeTab' => $activeTab,
            'prevDate' => $prevDate,
            'nextDate' => $nextDate,
            'slotsForDay' => $slotsForDay,
            'selectedSchedule' => $selectedSchedule,
            'canCheckAttendance' => $canCheckAttendance,
            'isSelectedDateCancelled' => $isSelectedDateCancelled,
            'weekStart' => $weekStart,
            'weekEnd' => $weekEnd,
            'previousWeekDate' => $previousWeekDate,
            'nextWeekDate' => $nextWeekDate,
            'weeklySchedule' => $weeklySchedule,
            'calendarMonth' => $calendarMonth,
            'previousCalendarDate' => $previousCalendarDate,
            'nextCalendarDate' => $nextCalendarDate,
            'monthGridDates' => $monthGridDates,
        ]);
    }

    public function subjects(Request $request): View
    {
        $user = $request->user();

        /** @var FacultyMember $faculty */
        $faculty = $user->facultyMember ?? FacultyMember::firstOrCreate(
            ['user_id' => $user->user_id],
            [
                'full_name' => $user->name,
                'department' => 'School of Information Technology',
                'suppress_schedule_warnings' => false,
            ]
        );

        $courses = Course::with(['schoolYear', 'schedules'])
            ->withCount('enrollments')
            ->where('faculty_id', $faculty->faculty_id)
            ->where('is_archived', false)
            ->orderBy('subject_code')
            ->get();

        $archivedCourses = Course::with(['schoolYear', 'schedules'])
            ->withCount('enrollments')
            ->where('faculty_id', $faculty->faculty_id)
            ->where('is_archived', true)
            ->orderBy('subject_code')
            ->get();

        return view('faculty.subjects', compact('courses', 'archivedCourses'));
    }

    /**
     * Store or update attendance records for a class session.
     */
    public function storeAttendance(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,course_id'],
            'session_date' => ['required', 'date'],
            'schedule_id' => ['nullable', 'integer', 'exists:course_schedules,schedule_id'],
            'attendance' => ['required', 'array'],
            'attendance.*.enrollment_id' => ['required', 'integer', 'exists:enrollments,enrollment_id'],
            'attendance.*.status' => ['required', 'in:present,late,absent,excused'],
            'attendance.*.hours_absent' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'attendance.*.remarks' => ['nullable', 'string', 'max:255'],
        ]);

        /** @var FacultyMember $faculty */
        $faculty = $request->user()->facultyMember;
        $course = Course::with('schedules')->where('course_id', $validated['course_id'])->firstOrFail();

        if ($course->faculty_id !== $faculty->faculty_id) {
            abort(403, 'Unauthorized access to this course.');
        }
        abort_if($course->is_archived, 404, 'This class list is archived.');

        $sessionDate = Carbon::parse($validated['session_date'])->toDateString();
        $scheduleId = $validated['schedule_id'] ?? null;
        try {
            if ($scheduleId !== null) {
                $schedule = $this->scheduleForCourse($course, (int) $scheduleId);

                $this->ensureScheduleOccurrenceAvailable($schedule, $sessionDate);
            } else {
                $this->ensureDateHasScheduledClass($course, $sessionDate);
            }
        } catch (ValidationException $exception) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'error' => $exception->errors()['session_date'][0],
                ], 422);
            }

            throw $exception;
        }
        $isOutOfSchedule = ! $this->attendanceService->isDateOnSchedule($course, $sessionDate);
        $enrollmentIds = collect($validated['attendance'])
            ->pluck('enrollment_id')
            ->unique()
            ->values();
        $courseId = $course->course_id;

        DB::transaction(function () use ($validated, $faculty, $sessionDate, $scheduleId, $isOutOfSchedule, $enrollmentIds, $courseId): void {
            $enrollmentsById = Enrollment::with('latestDroppingTransaction.latestProcessedReadmissionRequest')
                ->where('course_id', $courseId)
                ->whereIn('enrollment_id', $enrollmentIds)
                ->get()
                ->keyBy('enrollment_id');

            if ($enrollmentsById->count() !== $enrollmentIds->count()) {
                throw ValidationException::withMessages([
                    'attendance' => 'Each attendance record must belong to the selected course.',
                ]);
            }

            foreach ($validated['attendance'] as $entry) {
                $enrollment = $enrollmentsById->get($entry['enrollment_id']);

                if (! $enrollment) {
                    continue;
                }

                // Allow attendance again after OSA clears the latest drop.
                if (! $enrollment->canRecordAttendance()) {
                    continue;
                }

                $hoursAbsent = ($entry['status'] === 'absent' && isset($entry['hours_absent']) && is_numeric($entry['hours_absent']))
                    ? (float) $entry['hours_absent']
                    : null;

                $recordQuery = AttendanceRecord::where('enrollment_id', $enrollment->enrollment_id)
                    ->whereDate('session_date', $sessionDate);
                $existingRecord = (clone $recordQuery)->where('schedule_id', $scheduleId)->first();

                if (! $existingRecord && $scheduleId !== null) {
                    $existingRecord = (clone $recordQuery)->whereNull('schedule_id')->first();
                }

                $attributes = [
                    'schedule_id' => $scheduleId,
                    'recorded_by' => $faculty->faculty_id,
                    'status' => $entry['status'],
                    'grading_period' => null,
                    'hours_absent' => $hoursAbsent,
                    'remarks' => $entry['remarks'] ?? null,
                    'is_out_of_schedule' => $isOutOfSchedule,
                ];

                if ($existingRecord) {
                    $existingRecord->update($attributes);
                } else {
                    AttendanceRecord::create([
                        'enrollment_id' => $enrollment->enrollment_id,
                        'session_date' => $sessionDate,
                        ...$attributes,
                    ]);
                }
            }
        });

        $message = "Attendance records successfully saved for {$sessionDate}.";

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return redirect()->route('faculty.dashboard', [
            'course_id' => $course->course_id,
            'date' => $sessionDate,
            'schedule_id' => $scheduleId,
            'tab' => $request->input('tab', 'check'),
        ])->with('success', $message);
    }

    /**
     * Import attendance from a CSV or Excel workbook.
     */
    public function importAttendance(Request $request, AttendanceImportService $importService): RedirectResponse
    {
        $file = $request->file('file');
        if ($file instanceof UploadedFile && ! $file->isValid()) {
            $message = match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE => 'The file exceeds the server upload limit. Choose a smaller file or increase upload_max_filesize and restart PHP.',
                UPLOAD_ERR_FORM_SIZE => 'The file exceeds the maximum size allowed by this form.',
                UPLOAD_ERR_PARTIAL => 'The file upload was interrupted. Please select it again and retry.',
                UPLOAD_ERR_NO_TMP_DIR => 'The server is missing its temporary upload folder. Please contact the administrator.',
                UPLOAD_ERR_CANT_WRITE => 'The server could not save the uploaded file. Please contact the administrator.',
                UPLOAD_ERR_EXTENSION => 'A server extension stopped the file upload. Please contact the administrator.',
                default => 'The file could not be uploaded. Please select it again and retry.',
            };

            return back()
                ->withErrors(['file' => $message])
                ->withInput($request->except('file'));
        }

        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,course_id'],
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'extensions:csv,xlsx', 'max:5120'],
        ]);

        $faculty = $request->user()->facultyMember;
        $course = Course::with('schedules')->where('course_id', $validated['course_id'])->firstOrFail();
        abort_unless($course->faculty_id === $faculty?->faculty_id, 403, 'Unauthorized access to this course.');
        abort_if($course->is_archived, 404, 'This class list is archived.');
        try {
            $rows = $importService->rows($validated['file']);
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['file' => $exception->getMessage()])->withInput();
        }

        $dates = collect($rows)->pluck('meeting_date')->unique()->values();
        foreach ($dates as $sessionDate) {
            try {
                $this->ensureDateHasScheduledClass($course, $sessionDate);
            } catch (ValidationException $exception) {
                return back()
                    ->withErrors(['file' => $exception->errors()['session_date'][0]])
                    ->withInput($request->except('file'));
            }
        }

        $scheduleIdByDate = collect();
        $scheduleIdByDateOccurrence = collect();
        $hasDateOccurrences = collect($rows)->contains(fn (array $row): bool => $row['date_occurrence'] !== null);
        foreach ($dates as $sessionDate) {
            $meetingDay = Carbon::parse($sessionDate)->format('D');
            $scheduledSlots = $course->schedules
                ->filter(fn (CourseSchedule $schedule): bool => $schedule->day_of_week === $meetingDay)
                ->sortBy(fn (CourseSchedule $schedule): string => $schedule->start_time.'|'.$schedule->schedule_id)
                ->values();
            $availableSlots = $scheduledSlots->filter(fn (CourseSchedule $schedule): bool => ! DB::table('course_schedule_cancellations')
                ->where('schedule_id', $schedule->schedule_id)
                ->whereDate('session_date', $sessionDate)
                ->exists())->values();

            if ($hasDateOccurrences) {
                $occurrences = collect($rows)
                    ->filter(fn (array $row): bool => $row['meeting_date'] === $sessionDate && $row['date_occurrence'] !== null)
                    ->pluck('date_occurrence')
                    ->unique()
                    ->sort()
                    ->values();

                foreach ($occurrences as $occurrence) {
                    $slot = $availableSlots->get($occurrence - 1);
                    if ($slot === null && $availableSlots->isNotEmpty()) {
                        return back()->withErrors([
                            'file' => "Date {$sessionDate} has more repeated date columns than available scheduled meetings.",
                        ])->withInput();
                    }

                    $scheduleIdByDateOccurrence->put($sessionDate.'|'.$occurrence, $slot?->schedule_id);
                }

                $scheduleIdByDate->put($sessionDate, null);

                continue;
            }

            if ($availableSlots->count() > 1) {
                return back()->withErrors([
                    'file' => "Date {$sessionDate} has multiple scheduled meetings. Use a separate date column for each meeting.",
                ])->withInput();
            }

            if ($availableSlots->count() === 1) {
                $scheduleIdByDate->put($sessionDate, $availableSlots->first()->schedule_id);

                continue;
            }

            $scheduleIdByDate->put($sessionDate, null);
        }

        $studentNumbers = collect($rows)->pluck('student_number')->unique()->values();
        $attendanceKeys = collect($rows)->map(fn (array $row): string => $row['meeting_date'].'|'.($row['date_occurrence'] ?? '').'|'.$row['student_number']);
        if ($studentNumbers->contains('') || $attendanceKeys->count() !== $attendanceKeys->unique()->count()) {
            return back()->withErrors(['file' => 'Each student can have only one attendance mark per meeting date.'])->withInput();
        }

        $enrollmentsByStudentNumber = Enrollment::with([
            'student',
            'latestDroppingTransaction.latestProcessedReadmissionRequest',
        ])
            ->where('course_id', $course->course_id)
            ->whereHas('student', fn ($query) => $query->whereIn('student_number', $studentNumbers))
            ->get()
            ->keyBy(fn (Enrollment $enrollment): string => $enrollment->student->student_number);

        foreach ($rows as $row) {
            $enrollment = $enrollmentsByStudentNumber->get($row['student_number']);
            if (! in_array($row['status'], ['present', 'absent', 'late', 'excused'], true)) {
                return back()->withErrors(['file' => "Row {$row['row']} has an invalid status. Use A, P, L, or E."])->withInput();
            }
            if (! $enrollment) {
                return back()->withErrors(['file' => "Student {$row['student_number']} on row {$row['row']} is not enrolled in this course."])->withInput();
            }
            if (! $enrollment->canRecordAttendance()) {
                return back()->withErrors(['file' => "Student {$row['student_number']} on row {$row['row']} has been dropped from this course."])->withInput();
            }
        }

        DB::transaction(function () use ($rows, $enrollmentsByStudentNumber, $faculty, $scheduleIdByDate, $scheduleIdByDateOccurrence, $course): void {
            foreach ($rows as $row) {
                $enrollment = $enrollmentsByStudentNumber->get($row['student_number']);
                $scheduleId = $row['date_occurrence'] !== null
                    ? $scheduleIdByDateOccurrence->get($row['meeting_date'].'|'.$row['date_occurrence'])
                    : $scheduleIdByDate->get($row['meeting_date']);
                $schedule = $scheduleId !== null
                    ? $course->schedules->firstWhere('schedule_id', $scheduleId)
                    : null;
                $hoursAbsent = $row['status'] === 'absent' && $schedule !== null
                    ? round(Carbon::parse($schedule->start_time)->diffInMinutes(Carbon::parse($schedule->end_time)) / 60.0, 2)
                    : null;
                $recordQuery = AttendanceRecord::where('enrollment_id', $enrollment->enrollment_id)
                    ->whereDate('session_date', $row['meeting_date'])
                    ->where('schedule_id', $scheduleId);
                $existingRecord = (clone $recordQuery)->first();

                $attributes = [
                    'schedule_id' => $scheduleId,
                    'recorded_by' => $faculty->faculty_id,
                    'grading_period' => null,
                    'status' => $row['status'],
                    'hours_absent' => $hoursAbsent,
                    'remarks' => $row['remarks'],
                    'is_out_of_schedule' => $scheduleId === null,
                ];

                if ($existingRecord) {
                    $existingRecord->update($attributes);
                } else {
                    AttendanceRecord::create([
                        'enrollment_id' => $enrollment->enrollment_id,
                        'session_date' => $row['meeting_date'],
                        ...$attributes,
                    ]);
                }
            }
        });

        $latestMeetingDate = $dates->sort()->last();

        return redirect()->route('faculty.dashboard', [
            'course_id' => $course->course_id,
            'date' => $latestMeetingDate,
            'tab' => 'meeting',
        ])->with('success', count($rows).' attendance marks imported across '.count($dates).' meeting dates.');
    }

    public function clearMeeting(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,course_id'],
            'session_date' => ['required', 'date'],
            'schedule_id' => ['present', 'nullable', 'integer', 'exists:course_schedules,schedule_id'],
        ]);

        $course = Course::query()->findOrFail($validated['course_id']);
        $this->authorizeFacultyCourse($request, $course);
        $scheduleId = $validated['schedule_id'];

        if ($scheduleId !== null) {
            $schedule = $this->scheduleForCourse($course, (int) $scheduleId);
            abort_unless(
                $schedule->day_of_week === Carbon::parse($validated['session_date'])->format('D'),
                422,
                'The schedule does not match the meeting date.',
            );
        }

        try {
            $enrollmentIds = Enrollment::query()
                ->where('course_id', $course->course_id)
                ->select('enrollment_id');
            $records = AttendanceRecord::query()
                ->whereIn('enrollment_id', $enrollmentIds)
                ->whereDate('session_date', Carbon::parse($validated['session_date'])->toDateString());
            $scheduleId === null
                ? $records->whereNull('schedule_id')
                : $records->where('schedule_id', $scheduleId);
            $deletedCount = $records->delete();

            return back()->with('success', "{$deletedCount} attendance marks cleared for the selected meeting.");
        } catch (\Throwable $exception) {
            report($exception);

            return back()->with('error', 'Failed to clear attendance marks for this meeting. Please try again.');
        }
    }

    public function deleteMeeting(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,course_id'],
            'session_date' => ['required', 'date'],
            'schedule_id' => ['required', 'integer', 'exists:course_schedules,schedule_id'],
        ]);

        $course = Course::query()->findOrFail($validated['course_id']);
        $this->authorizeFacultyCourse($request, $course);
        $schedule = $this->scheduleForCourse($course, (int) $validated['schedule_id']);
        $sessionDate = Carbon::parse($validated['session_date'])->toDateString();

        abort_unless($schedule->day_of_week === Carbon::parse($sessionDate)->format('D'), 422, 'The schedule does not match the meeting date.');

        try {
            DB::transaction(function () use ($request, $course, $schedule, $sessionDate): void {
                $enrollmentIds = Enrollment::query()
                    ->where('course_id', $course->course_id)
                    ->select('enrollment_id');
                AttendanceRecord::query()
                    ->whereIn('enrollment_id', $enrollmentIds)
                    ->whereDate('session_date', $sessionDate)
                    ->where('schedule_id', $schedule->schedule_id)
                    ->delete();

                DB::table('course_schedule_cancellations')->updateOrInsert(
                    ['schedule_id' => $schedule->schedule_id, 'session_date' => $sessionDate],
                    [
                        'cancelled_by' => $request->user()->facultyMember->faculty_id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ],
                );
            });

            return back()->with('success', 'The selected dated meeting was deleted. The recurring weekly schedule remains unchanged.');
        } catch (\Throwable $exception) {
            report($exception);

            return back()->with('error', 'Failed to delete the scheduled meeting occurrence. Please try again.');
        }
    }

    private function authorizeFacultyCourse(Request $request, Course $course): void
    {
        abort_unless($course->faculty_id === $request->user()->facultyMember?->faculty_id, 403, 'Unauthorized access to this course.');
        abort_if($course->is_archived, 404, 'This class list is archived.');
    }

    private function scheduleForCourse(Course $course, int $scheduleId): CourseSchedule
    {
        return CourseSchedule::query()
            ->where('course_id', $course->course_id)
            ->findOrFail($scheduleId);
    }

    private function ensureScheduleOccurrenceAvailable(CourseSchedule $schedule, string $sessionDate): void
    {
        if ($schedule->day_of_week !== Carbon::parse($sessionDate)->format('D')) {
            throw ValidationException::withMessages([
                'session_date' => 'The schedule does not match the meeting date.',
            ]);
        }

        if (DB::table('course_schedule_cancellations')
            ->where('schedule_id', $schedule->schedule_id)
            ->whereDate('session_date', $sessionDate)
            ->exists()) {
            throw ValidationException::withMessages([
                'session_date' => 'The selected dated meeting has been cancelled.',
            ]);
        }
    }

    private function ensureDateHasScheduledClass(Course $course, string $sessionDate): void
    {
        $scheduledSlots = $course->schedules
            ->filter(fn (CourseSchedule $schedule): bool => $schedule->day_of_week === Carbon::parse($sessionDate)->format('D'));
        if ($scheduledSlots->isEmpty()) {
            throw ValidationException::withMessages([
                'session_date' => 'Attendance can only be recorded on scheduled class dates.',
            ]);
        }

        $cancelledScheduleIds = DB::table('course_schedule_cancellations')
            ->whereIn('schedule_id', $scheduledSlots->pluck('schedule_id'))
            ->whereDate('session_date', $sessionDate)
            ->pluck('schedule_id');

        if (! $scheduledSlots->contains(fn (CourseSchedule $schedule): bool => ! $cancelledScheduleIds->contains($schedule->schedule_id))) {
            throw ValidationException::withMessages([
                'session_date' => 'All scheduled meetings on this date have been cancelled.',
            ]);
        }
    }

    /**
     * Record or update attendance for a single student on a given date (used by Blackboard grid).
     */
    public function recordSingleAttendance(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,course_id'],
            'enrollment_id' => ['required', 'integer', 'exists:enrollments,enrollment_id'],
            'session_date' => ['required', 'date'],
            'status' => ['required', 'in:present,late,absent,excused'],
            'hours_absent' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'remarks' => ['nullable', 'string', 'max:255'],
            'schedule_id' => ['nullable', 'integer', 'exists:course_schedules,schedule_id'],
        ]);

        /** @var FacultyMember $faculty */
        $faculty = $request->user()->facultyMember;
        $course = Course::with('schedules')->where('course_id', $validated['course_id'])->firstOrFail();

        if ($course->faculty_id !== $faculty->faculty_id) {
            abort(403, 'Unauthorized access to this course.');
        }
        abort_if($course->is_archived, 404, 'This class list is archived.');

        $enrollment = Enrollment::with([
            'student',
            'attendanceRecords',
            'latestDroppingTransaction.latestProcessedReadmissionRequest',
        ])->where('course_id', $course->course_id)
            ->where('enrollment_id', $validated['enrollment_id'])
            ->firstOrFail();

        if (! $enrollment->canRecordAttendance()) {
            if ($request->wantsJson()) {
                return response()->json(['error' => 'Cannot record attendance for a dropped student.'], 422);
            }

            return back()->with('error', 'Cannot record attendance for a dropped student.');
        }

        $sessionDate = Carbon::parse($validated['session_date'])->toDateString();
        $scheduleId = $validated['schedule_id'] ?? null;
        try {
            if ($scheduleId !== null) {
                $schedule = $this->scheduleForCourse($course, (int) $scheduleId);

                $this->ensureScheduleOccurrenceAvailable($schedule, $sessionDate);
            } else {
                $this->ensureDateHasScheduledClass($course, $sessionDate);
            }
        } catch (ValidationException $exception) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'error' => $exception->errors()['session_date'][0],
                ], 422);
            }

            throw $exception;
        }

        $scheduleDurationHours = $this->attendanceService->calculateSessionHours($course, $sessionDate, $scheduleId);
        $requestedAbsentHours = $validated['hours_absent'] ?? null;

        if ($validated['status'] === 'absent' && $requestedAbsentHours !== null) {
            $requestedAbsentHours = (float) $requestedAbsentHours;
            $usesHalfHourIncrement = abs(($requestedAbsentHours * 2) - round($requestedAbsentHours * 2)) < 0.00001;

            if ($requestedAbsentHours < 0.5 || $requestedAbsentHours > $scheduleDurationHours || ! $usesHalfHourIncrement) {
                throw ValidationException::withMessages([
                    'hours_absent' => "Absent hours must use 0.5-hour increments between 0.5 and {$scheduleDurationHours} hours for the selected meeting.",
                ]);
            }
        }

        $isOutOfSchedule = ! $this->attendanceService->isDateOnSchedule($course, $sessionDate);

        $existingRecord = $enrollment->attendanceRecords->first(function ($r) use ($sessionDate, $scheduleId): bool {
            $dateMatch = Carbon::parse($r->session_date)->isSameDay($sessionDate);

            return $dateMatch && $r->schedule_id === $scheduleId;
        }) ?? ($scheduleId !== null
            ? $enrollment->attendanceRecords->first(fn (AttendanceRecord $r): bool => Carbon::parse($r->session_date)->isSameDay($sessionDate) && $r->schedule_id === null)
            : null);

        $hoursAbsent = ($validated['status'] === 'absent' && isset($validated['hours_absent']) && is_numeric($validated['hours_absent']))
            ? (float) $validated['hours_absent']
            : null;

        $attributes = [
            'schedule_id' => $scheduleId,
            'recorded_by' => $faculty->faculty_id,
            'status' => $validated['status'],
            'grading_period' => null,
            'hours_absent' => $hoursAbsent,
            'remarks' => $validated['remarks'] ?? null,
            'is_out_of_schedule' => $isOutOfSchedule,
        ];
        if ($existingRecord) {
            $existingRecord->update($attributes);
            $record = $existingRecord->refresh();
        } else {
            $record = AttendanceRecord::create([
                'enrollment_id' => $enrollment->enrollment_id,
                'session_date' => $sessionDate,
                ...$attributes,
            ]);
        }

        $enrollment->load('attendanceRecords', 'latestDroppingTransaction');
        $absentHours = $this->attendanceService->calculateStudentAbsenceHours($enrollment);
        $dropCycleAbsenceHours = $this->attendanceService->calculateDropCycleAbsenceHours($enrollment);
        $dropCycleAbsenceCount = $this->attendanceService->calculateDropCycleAbsenceCount($enrollment);
        $consecutiveAbsences = $this->attendanceService->calculateConsecutiveAbsenceCount($enrollment);
        $maximumAbsenceHours = $this->attendanceService->maximumAllowableAbsenceHours($course);
        $overallScore = $this->attendanceService->calculateOverallScore($course, $absentHours);
        $isDropEligible = $this->attendanceService->isDropEligible($dropCycleAbsenceCount, $consecutiveAbsences);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Attendance saved.',
                'record' => [
                    'attendance_id' => $record->attendance_id,
                    'status' => $record->status,
                    'hours_absent' => $record->hours_absent,
                    'remarks' => $record->remarks,
                    'session_date' => $record->session_date->toDateString(),
                    'schedule_id' => $record->schedule_id,
                ],
                'stats' => [
                    'overall_score' => $overallScore,
                    'absent_hours' => $absentHours,
                    'drop_cycle_absence_hours' => $dropCycleAbsenceHours,
                    'drop_cycle_absence_count' => $dropCycleAbsenceCount,
                    'consecutive_absences' => $consecutiveAbsences,
                    'maximum_absence_hours' => $maximumAbsenceHours,
                    'accumulated_drop_threshold_absences' => AttendanceService::ACCUMULATED_DROP_THRESHOLD_ABSENCES,
                    'consecutive_drop_threshold_absences' => AttendanceService::CONSECUTIVE_DROP_THRESHOLD_ABSENCES,
                    'absence_percentage' => $this->attendanceService->calculateAbsencePercentage($course, $absentHours),
                    'maximum_absence_percentage' => $this->attendanceService->maximumAllowableAbsencePercentage(),
                    'is_drop_eligible' => $isDropEligible,
                    'is_permanent_drop_eligible' => $absentHours >= $maximumAbsenceHours,
                    'presences' => $enrollment->attendanceRecords->where('status', 'present')->count(),
                    'lates' => $enrollment->attendanceRecords->where('status', 'late')->count(),
                    'absences' => $enrollment->attendanceRecords->where('status', 'absent')->count(),
                    'excused' => $enrollment->attendanceRecords->where('status', 'excused')->count(),
                ],
            ]);
        }

        return back()->with('success', 'Attendance record updated.');
    }

    /**
     * Drop a student from a course at the faculty member's discretion.
     */
    public function dropStudent(Request $request, Enrollment $enrollment): RedirectResponse|JsonResponse
    {
        /** @var FacultyMember $faculty */
        $faculty = $request->user()->facultyMember;

        if ($enrollment->course->faculty_id !== $faculty->faculty_id) {
            abort(403, 'Unauthorized access to this student enrollment.');
        }
        abort_if($enrollment->course->is_archived, 404, 'This class list is archived.');

        $enrollment->loadMissing('latestDroppingTransaction.latestProcessedReadmissionRequest');

        if (! $enrollment->canRecordAttendance()) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'error' => 'This student is already marked as dropped.',
                ], 409);
            }

            return back()->with('info', 'This student is already marked as dropped.');
        }

        $isMeetingPanelRequest = $request->boolean('meeting_panel');

        if ($isMeetingPanelRequest) {
            $instructorReason = $request->input('instructor_reason');
            $request->merge([
                'instructor_reason' => is_string($instructorReason) ? trim($instructorReason) : $instructorReason,
            ]);
            $validated = $request->validate([
                'meeting_panel' => ['required', 'boolean'],
                'referral_type' => ['required', 'in:attendance'],
                'drop_confirmed' => ['required', 'accepted'],
                'instructor_reason' => ['required', 'string', 'min:2', 'max:1000', 'regex:/\S/'],
            ]);
            $referralType = $validated['referral_type'];
            $instructorReason = $validated['instructor_reason'];
        } else {
            $validated = $request->validate([
                'referral_type' => ['nullable', 'in:attendance,circumstance'],
                'drop_confirmed' => ['nullable', 'boolean'],
                'instructor_reason' => ['required', 'string', 'max:1000'],
            ]);
            $referralType = $validated['referral_type'] ?? 'attendance';
            $instructorReason = $validated['instructor_reason'];
        }

        $dropConfirmed = $request->boolean('drop_confirmed');
        $enrollment->loadMissing('course.schedules', 'attendanceRecords', 'latestDroppingTransaction');
        $absenceHours = $this->attendanceService->calculateStudentAbsenceHours($enrollment);
        $dropCycleAbsenceCount = $this->attendanceService->calculateDropCycleAbsenceCount($enrollment);
        $consecutiveAbsences = $this->attendanceService->calculateConsecutiveAbsenceCount($enrollment);
        $isDropEligible = $this->attendanceService->isDropEligible($dropCycleAbsenceCount, $consecutiveAbsences);
        $maximumAbsenceHours = $this->attendanceService->maximumAllowableAbsenceHours($enrollment->course);

        try {
            $result = DB::transaction(function () use (
                $enrollment,
                $faculty,
                $absenceHours,
                $isDropEligible,
                $maximumAbsenceHours,
                $referralType,
                $dropConfirmed,
                $instructorReason,
            ): array {
                $lockedEnrollment = Enrollment::query()
                    ->whereKey($enrollment->enrollment_id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $lockedEnrollment->load('latestDroppingTransaction.latestProcessedReadmissionRequest');

                if (! $lockedEnrollment->canRecordAttendance()) {
                    return ['status' => 'already_dropped', 'drop' => null];
                }

                $dropCount = DroppingTransaction::query()
                    ->where('enrollment_id', $lockedEnrollment->enrollment_id)
                    ->count();

                if ($dropCount >= DroppingTransaction::MAX_SYSTEM_DROP_COUNT) {
                    return ['status' => 'drop_limit_reached', 'drop' => null];
                }

                if ($dropCount >= DroppingTransaction::STANDARD_DROP_LIMIT && ! $dropConfirmed) {
                    return ['status' => 'fourth_drop_requires_confirmation', 'drop' => null];
                }

                if (! $isDropEligible && ! $dropConfirmed) {
                    return ['status' => 'below_threshold_requires_confirmation', 'drop' => null];
                }

                $dropType = match (true) {
                    $absenceHours >= $maximumAbsenceHours => DroppingTransaction::TYPE_PERMANENT,
                    $referralType === 'circumstance' => DroppingTransaction::TYPE_INSTRUCTOR_REFERRAL,
                    ! $isDropEligible => DroppingTransaction::TYPE_INSTRUCTOR_REFERRAL,
                    default => DroppingTransaction::TYPE_WEEKLY_HOURS,
                };

                $lockedEnrollment->update(['status' => 'dropped']);
                $sequence = $dropCount + 1;

                $drop = DroppingTransaction::create([
                    'enrollment_id' => $lockedEnrollment->enrollment_id,
                    'dropped_by' => $faculty->faculty_id,
                    'absence_hours_at_drop' => $absenceHours,
                    'sequence_in_cycle' => $sequence,
                    'drop_date' => now()->toDateString(),
                    'drop_type' => $dropType,
                    'instructor_reason' => $instructorReason,
                ]);

                if ($enrollment->student_id) {
                    Notification::create([
                        'student_id' => $enrollment->student_id,
                        'notification_type' => 'student_dropped',
                        'channel' => 'email',
                        'message' => "You have been dropped from {$enrollment->course->subject_code} by your faculty member. Contact your faculty member for more information.",
                        'sent_at' => now(),
                    ]);
                }

                return ['status' => 'created', 'drop' => $drop];
            });

            if ($result['status'] !== 'created') {
                [$status, $message] = match ($result['status']) {
                    'drop_limit_reached' => [422, 'This enrollment has reached the '.DroppingTransaction::MAX_SYSTEM_DROP_COUNT.'-drop maximum. No additional drops can be recorded.'],
                    'fourth_drop_requires_confirmation' => [422, 'This is drop number '.(DroppingTransaction::STANDARD_DROP_LIMIT + 1).' and requires explicit faculty discretion confirmation.'],
                    'below_threshold_requires_confirmation' => [422, 'This drop is below the absence thresholds and requires explicit faculty confirmation.'],
                    default => [409, 'This student is already marked as dropped.'],
                };

                if ($request->wantsJson()) {
                    return response()->json([
                        'success' => false,
                        'error' => $message,
                    ], $status);
                }

                return back()->with($status === 409 ? 'info' : 'error', $message);
            }

            /** @var DroppingTransaction $drop */
            $drop = $result['drop'];
            $dropType = $drop->drop_type;
            $message = $dropType === DroppingTransaction::TYPE_PERMANENT
                ? "Student {$enrollment->student->fullName} has been marked for permanent dropping and referred to OSA. The stated reason has been recorded for OSA. OSA may still review a readmission request."
                : ($dropType === DroppingTransaction::TYPE_INSTRUCTOR_REFERRAL
                    ? "Student {$enrollment->student->fullName} has been dropped from the course. The stated reason has been recorded for OSA."
                    : "Student {$enrollment->student->fullName} has been dropped to OSA for readmission review. The stated reason has been recorded for OSA.");

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'drop' => [
                        'sequence' => $drop->sequence_in_cycle,
                        'can_drop_again' => $drop->sequence_in_cycle < DroppingTransaction::MAX_SYSTEM_DROP_COUNT,
                        'date' => $drop->drop_date?->format('M j, Y'),
                        'absence_hours' => (float) $drop->absence_hours_at_drop,
                        'type' => $drop->drop_type,
                        'osa_status' => 'Dropped',
                        'status' => 'Awaiting student request',
                    ],
                ]);
            }

            return back()->with('success', $message);
        } catch (\Throwable $exception) {
            report($exception);

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'error' => 'Failed to drop student. Please try again.',
                ], 500);
            }

            return back()->with('error', 'Failed to drop student. Please try again.');
        }
    }

    /**
     * Toggle the suppression of out-of-schedule warnings.
     */
    public function toggleScheduleWarning(Request $request): RedirectResponse
    {
        /** @var FacultyMember $faculty */
        $faculty = $request->user()->facultyMember;
        $faculty->update([
            'suppress_schedule_warnings' => ! $faculty->suppress_schedule_warnings,
        ]);

        $status = $faculty->suppress_schedule_warnings ? 'suppressed' : 'enabled';

        return back()->with('info', "Out-of-schedule day warnings have been {$status}.");
    }

    /**
     * Get attendance history for a single student enrollment.
     */
    public function studentAttendanceHistory(Request $request, Enrollment $enrollment): JsonResponse
    {
        /** @var FacultyMember $faculty */
        $faculty = $request->user()->facultyMember;

        if ($enrollment->course->faculty_id !== $faculty->faculty_id) {
            abort(403, 'Unauthorized access.');
        }

        $records = $enrollment->attendanceRecords()
            ->orderBy('session_date', 'desc')
            ->get(['attendance_id', 'session_date', 'schedule_id', 'status', 'hours_absent', 'remarks', 'is_out_of_schedule']);

        return response()->json([
            'student_name' => $enrollment->student->fullName,
            'student_number' => $enrollment->student->student_number,
            'course' => "{$enrollment->course->subject_code} - {$enrollment->course->course_name}",
            'records' => $records,
        ]);
    }
}
