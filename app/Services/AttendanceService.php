<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\Enrollment;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

class AttendanceService
{
    public const ACCUMULATED_DROP_THRESHOLD_ABSENCES = 5;

    public const CONSECUTIVE_DROP_THRESHOLD_ABSENCES = 3;

    private const MAXIMUM_ABSENCE_PERCENTAGE = 0.20;

    /**
     * Determine the duration in hours for a class session on a given date.
     */
    public function calculateSessionHours(Course $course, CarbonInterface|string $date, ?int $scheduleId = null): float
    {
        $dayOfWeek = Carbon::parse($date)->format('D');
        $schedule = $scheduleId === null
            ? null
            : $course->schedules->firstWhere('schedule_id', $scheduleId);
        $schedule ??= $course->schedules->firstWhere('day_of_week', $dayOfWeek);

        if ($schedule && $schedule->start_time && $schedule->end_time) {
            $start = Carbon::parse($schedule->start_time);
            $end = Carbon::parse($schedule->end_time);
            $hours = round($start->diffInMinutes($end) / 60.0, 2);

            if ($hours > 0) {
                return $hours;
            }
        }

        $schedulesCount = max(1, $course->schedules->count());

        return round($course->hours_per_week / $schedulesCount, 2);
    }

    /**
     * Check if a given date corresponds to an official meeting day on the course schedule.
     */
    public function isDateOnSchedule(Course $course, CarbonInterface|string $date): bool
    {
        $dayOfWeek = Carbon::parse($date)->format('D');

        return $course->schedules->contains('day_of_week', $dayOfWeek);
    }

    /**
     * Calculate total absence hours accumulated by an enrolled student.
     */
    public function calculateStudentAbsenceHours(Enrollment $enrollment): float
    {
        $absentRecords = $enrollment->relationLoaded('attendanceRecords')
            ? $enrollment->attendanceRecords->whereIn('status', ['absent', 'late'])
            : $enrollment->attendanceRecords()->whereIn('status', ['absent', 'late'])->get();

        $course = $enrollment->relationLoaded('course')
            ? $enrollment->course
            : $enrollment->course()->with('schedules')->firstOrFail();

        return $this->calculateAbsenceHours($course, $absentRecords);
    }

    /**
     * Calculate absence-equivalent hours since the latest drop.
     */
    public function calculateDropCycleAbsenceHours(Enrollment $enrollment): float
    {
        $course = $enrollment->relationLoaded('course')
            ? $enrollment->course
            : $enrollment->course()->with('schedules')->firstOrFail();

        return $this->calculateAbsenceHours(
            $course,
            $this->dropCycleAttendanceRecords($enrollment)->whereIn('status', ['absent', 'late']),
        );
    }

    /**
     * Count absences since the latest drop, with three late marks counting as one absence.
     */
    public function calculateDropCycleAbsenceCount(Enrollment $enrollment): float
    {
        $attendanceRecords = $this->dropCycleAttendanceRecords($enrollment);
        $absences = $attendanceRecords->where('status', 'absent')->count();
        $lateAbsences = $attendanceRecords->where('status', 'late')->count() / 3;

        return round($absences + $lateAbsences, 2);
    }

    /**
     * Find the longest run of consecutive scheduled sessions marked absent since the latest drop.
     */
    public function calculateConsecutiveAbsenceCount(Enrollment $enrollment): int
    {
        $course = $enrollment->relationLoaded('course')
            ? $enrollment->course
            : $enrollment->course()->with('schedules')->firstOrFail();

        if (! $course->relationLoaded('schedules')) {
            $course->load('schedules');
        }

        $scheduleStartTimes = $course->schedules->mapWithKeys(
            fn (CourseSchedule $schedule): array => [(string) $schedule->schedule_id => (string) $schedule->start_time],
        );
        $attendanceRecords = $this->dropCycleAttendanceRecords($enrollment)
            ->reject(fn (AttendanceRecord $record): bool => (bool) $record->is_out_of_schedule)
            ->sortBy(fn (AttendanceRecord $record): string => implode('|', [
                Carbon::parse($record->session_date)->toDateString(),
                $scheduleStartTimes->get((string) $record->schedule_id, '00:00:00'),
                str_pad((string) $record->attendance_id, 12, '0', STR_PAD_LEFT),
            ]));

        $currentStreak = 0;
        $longestStreak = 0;

        foreach ($attendanceRecords as $record) {
            $currentStreak = $record->status === 'absent' ? $currentStreak + 1 : 0;
            $longestStreak = max($longestStreak, $currentStreak);
        }

        return $longestStreak;
    }

    /**
     * Determine whether either attendance drop threshold has been met in the current cycle.
     */
    public function isDropEligible(float $dropCycleAbsenceCount, int $consecutiveAbsences): bool
    {
        return $consecutiveAbsences >= self::CONSECUTIVE_DROP_THRESHOLD_ABSENCES
            || $dropCycleAbsenceCount >= self::ACCUMULATED_DROP_THRESHOLD_ABSENCES;
    }

    /**
     * Calculate absence-equivalent hours, with three late marks counting as one missed session.
     *
     * @param  Collection<int, AttendanceRecord>  $absentRecords
     */
    public function calculateAbsenceHours(Course $course, iterable $absentRecords): float
    {
        $totalHours = 0.0;

        foreach ($absentRecords as $record) {
            if ($record->status === 'absent') {
                $hours = $record->hours_absent !== null
                    ? (float) $record->hours_absent
                    : $this->calculateSessionHours($course, $record->session_date, $record->schedule_id);
                $totalHours += $hours;
            } elseif ($record->status === 'late') {
                $totalHours += $this->calculateSessionHours($course, $record->session_date, $record->schedule_id) / 3;
            }
        }

        return round($totalHours, 2);
    }

    /**
     * Calculate the Blackboard-style overall attendance score percentage (0 to 100).
     * Formula:
     * - Present = 1.0
     * - Late = 0.5
     * - Absent = 0.0
     * - Excused = exempt (excluded from points earned and points possible)
     */
    public function calculateOverallScore(iterable $attendanceRecords): float
    {
        $earned = 0.0;
        $possible = 0.0;

        foreach ($attendanceRecords as $record) {
            if ($record->status === 'present') {
                $earned += 1.0;
                $possible += 1.0;
            } elseif ($record->status === 'late') {
                $earned += 0.5;
                $possible += 1.0;
            } elseif ($record->status === 'absent') {
                $earned += 0.0;
                $possible += 1.0;
            }
            // 'excused' is excluded from both earned and possible
        }

        if ($possible === 0.0) {
            return 100.0;
        }

        return round(($earned / $possible) * 100, 2);
    }

    public function totalSemesterHours(Course $course): float
    {
        return (float) $course->hours_per_week * (int) $course->weeks_per_semester;
    }

    /**
     * Calculate the 20% absence threshold from weekly hours and weeks per semester.
     */
    public function maximumAllowableAbsenceHours(Course $course): float
    {
        return round($this->totalSemesterHours($course) * self::MAXIMUM_ABSENCE_PERCENTAGE, 2);
    }

    /**
     * Calculate accumulated absences as a percentage of the semester's course hours.
     */
    public function calculateAbsencePercentage(Course $course, float $absenceHours): float
    {
        $totalSemesterHours = $this->totalSemesterHours($course);

        return $totalSemesterHours > 0
            ? round(($absenceHours / $totalSemesterHours) * 100, 2)
            : 0.0;
    }

    /**
     * Return the absence percentage at which a student reaches the drop limit.
     */
    public function maximumAllowableAbsencePercentage(): float
    {
        return self::MAXIMUM_ABSENCE_PERCENTAGE * 100;
    }

    /**
     * Return attendance records after the most recent drop for the current drop cycle.
     *
     * @return Collection<int, AttendanceRecord>
     */
    private function dropCycleAttendanceRecords(Enrollment $enrollment): Collection
    {
        $attendanceRecords = $enrollment->relationLoaded('attendanceRecords')
            ? $enrollment->attendanceRecords
            : $enrollment->attendanceRecords()->get();

        $latestDrop = $enrollment->relationLoaded('latestDroppingTransaction')
            ? $enrollment->latestDroppingTransaction
            : ($enrollment->relationLoaded('droppingTransactions')
                ? $enrollment->droppingTransactions->sortByDesc('drop_id')->first()
                : $enrollment->latestDroppingTransaction()->first());

        if ($latestDrop?->drop_date === null) {
            return $attendanceRecords;
        }

        return $attendanceRecords->filter(
            fn (AttendanceRecord $record): bool => Carbon::parse($record->session_date)
                ->isAfter($latestDrop->drop_date)
        );
    }
}
