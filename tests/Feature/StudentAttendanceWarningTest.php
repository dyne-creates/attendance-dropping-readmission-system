<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\DroppingTransaction;
use App\Models\Enrollment;
use App\Models\FacultyMember;
use App\Models\SchoolYear;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentAttendanceWarningTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_warns_as_student_approaches_attendance_drop_thresholds(): void
    {
        [$user, $faculty, $enrollment] = $this->createStudentEnrollment();

        foreach ([
            ['2026-10-05', 'absent'],
            ['2026-10-07', 'present'],
            ['2026-10-12', 'absent'],
            ['2026-10-14', 'present'],
            ['2026-10-19', 'absent'],
            ['2026-10-21', 'absent'],
        ] as [$date, $status]) {
            AttendanceRecord::create([
                'enrollment_id' => $enrollment->enrollment_id,
                'recorded_by' => $faculty->faculty_id,
                'session_date' => $date,
                'grading_period' => 'first_grading',
                'status' => $status,
                'hours_absent' => $status === 'absent' ? 1.25 : null,
            ]);
        }

        $response = $this->actingAs($user)->get(route('student.dashboard'));

        $response->assertSee('Drop threshold progress:')
            ->assertViewHas('enrollments', fn ($enrollments): bool => $enrollments->first()->absence_warning === 'approaching_limit'
                && $enrollments->first()->consecutive_absences === 2);
        $response->assertSee('aria-label="Drop threshold progress"', false);
        $response->assertSee('Absence warning');
        $response->assertSee('ring-amber-500/60');
    }

    public function test_dashboard_displays_remaining_absence_allowance_as_a_percentage(): void
    {
        [$user, $faculty, $enrollment] = $this->createStudentEnrollment();
        AttendanceRecord::create([
            'enrollment_id' => $enrollment->enrollment_id,
            'recorded_by' => $faculty->faculty_id,
            'session_date' => '2026-10-05',
            'status' => 'absent',
            'hours_absent' => 1.5,
        ]);

        $response = $this->actingAs($user)->get(route('student.dashboard'));

        $response->assertSee('86.11%')
            ->assertViewHas('enrollments', fn ($enrollments): bool => $enrollments->first()->overall_score === 86.11);
    }

    public function test_three_consecutive_scheduled_absences_make_student_eligible_for_faculty_referral(): void
    {
        [$user, $faculty, $enrollment] = $this->createStudentEnrollment();

        foreach (['2026-10-05', '2026-10-07', '2026-10-12'] as $date) {
            AttendanceRecord::create([
                'enrollment_id' => $enrollment->enrollment_id,
                'recorded_by' => $faculty->faculty_id,
                'session_date' => $date,
                'status' => 'absent',
            ]);
        }

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertSee('At least one drop threshold has been met:')
            ->assertSee('You will not be dropped automatically.')
            ->assertViewHas('enrollments', fn ($enrollments): bool => $enrollments->first()->absence_warning === 'drop_eligible');

        $this->assertSame('enrolled', $enrollment->fresh()->status);
    }

    public function test_late_marks_break_the_consecutive_absence_streak(): void
    {
        [$user, $faculty, $enrollment] = $this->createStudentEnrollment();

        foreach ([
            ['2026-10-05', 'absent'],
            ['2026-10-07', 'absent'],
            ['2026-10-12', 'late'],
            ['2026-10-14', 'absent'],
        ] as [$date, $status]) {
            AttendanceRecord::create([
                'enrollment_id' => $enrollment->enrollment_id,
                'recorded_by' => $faculty->faculty_id,
                'session_date' => $date,
                'status' => $status,
            ]);
        }

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertViewHas('enrollments', fn ($enrollments): bool => $enrollments->first()->drop_cycle_absence_count === 3.33
                && $enrollments->first()->consecutive_absences === 2
                && $enrollments->first()->absence_warning === null);
    }

    public function test_out_of_schedule_absences_do_not_form_a_consecutive_streak(): void
    {
        [$user, $faculty, $enrollment] = $this->createStudentEnrollment();

        foreach (['2026-10-06', '2026-10-08', '2026-10-09'] as $date) {
            AttendanceRecord::create([
                'enrollment_id' => $enrollment->enrollment_id,
                'recorded_by' => $faculty->faculty_id,
                'session_date' => $date,
                'status' => 'absent',
                'is_out_of_schedule' => true,
            ]);
        }

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertViewHas('enrollments', fn ($enrollments): bool => $enrollments->first()->drop_cycle_absence_count === 3.0
                && $enrollments->first()->consecutive_absences === 0
                && $enrollments->first()->absence_warning === null);
    }

    public function test_drop_thresholds_restart_after_the_latest_drop(): void
    {
        [$user, $faculty, $enrollment] = $this->createStudentEnrollment();

        foreach (['2026-10-05', '2026-10-07', '2026-10-12', '2026-10-14', '2026-10-19'] as $date) {
            AttendanceRecord::create([
                'enrollment_id' => $enrollment->enrollment_id,
                'recorded_by' => $faculty->faculty_id,
                'session_date' => $date,
                'status' => 'absent',
            ]);
        }

        DroppingTransaction::create([
            'enrollment_id' => $enrollment->enrollment_id,
            'dropped_by' => $faculty->faculty_id,
            'absence_hours_at_drop' => 4.5,
            'sequence_in_cycle' => 1,
            'drop_date' => '2026-10-12',
        ]);

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertViewHas('enrollments', fn ($enrollments): bool => $enrollments->first()->drop_cycle_absence_count === 2.0
                && $enrollments->first()->consecutive_absences === 2
                && $enrollments->first()->absence_warning === null);
    }

    public function test_dashboard_converts_three_lates_to_one_absence_equivalent(): void
    {
        [$user, $faculty, $enrollment] = $this->createStudentEnrollment(5);

        foreach (['2026-10-05', '2026-10-07', '2026-10-12'] as $date) {
            AttendanceRecord::create([
                'enrollment_id' => $enrollment->enrollment_id,
                'recorded_by' => $faculty->faculty_id,
                'session_date' => $date,
                'grading_period' => 'first_grading',
                'status' => 'late',
            ]);
        }

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertDontSee('Drop threshold progress:')
            ->assertViewHas('enrollments', fn ($enrollments): bool => $enrollments->first()->absence_hours === 2.5
                && $enrollments->first()->drop_cycle_absence_count === 1.0
                && $enrollments->first()->absence_warning === null);
    }

    public function test_dashboard_shows_critical_warning_when_maximum_absence_hours_are_reached(): void
    {
        [$user, $faculty, $enrollment] = $this->createStudentEnrollment();

        foreach ([
            '2026-10-05',
            '2026-10-07',
            '2026-10-12',
            '2026-10-14',
            '2026-10-19',
            '2026-10-21',
            '2026-10-26',
            '2026-10-28',
        ] as $date) {
            AttendanceRecord::create([
                'enrollment_id' => $enrollment->enrollment_id,
                'recorded_by' => $faculty->faculty_id,
                'session_date' => $date,
                'grading_period' => 'midterms',
                'status' => 'absent',
            ]);
        }

        $response = $this->actingAs($user)->get(route('student.dashboard'));

        $response->assertSee('Permanent-drop level reached at 20% of semester hours');
        $response->assertSee('12.00 of');
        $response->assertSee('10.80 allowable hours used')
            ->assertSee('OSA may still review and approve a readmission request.')
            ->assertSee('You will not be dropped automatically.');
        $response->assertSee('ring-rose-500/60');
        $this->assertSame('enrolled', $enrollment->fresh()->status);
    }

    public function test_five_accumulated_absences_trigger_drop_eligibility_even_when_streak_is_broken(): void
    {
        [$user, $faculty, $enrollment] = $this->createStudentEnrollment();

        foreach ([
            ['2026-10-05', 'absent'],
            ['2026-10-07', 'present'],
            ['2026-10-12', 'absent'],
            ['2026-10-14', 'present'],
            ['2026-10-19', 'absent'],
            ['2026-10-21', 'present'],
            ['2026-10-26', 'absent'],
            ['2026-10-28', 'present'],
            ['2026-11-02', 'absent'],
        ] as [$date, $status]) {
            AttendanceRecord::create([
                'enrollment_id' => $enrollment->enrollment_id,
                'recorded_by' => $faculty->faculty_id,
                'session_date' => $date,
                'grading_period' => 'first_grading',
                'status' => $status,
            ]);
        }

        $response = $this->actingAs($user)->get(route('student.dashboard'));

        $response->assertSee('At least one drop threshold has been met:')
            ->assertSee('5.00 accumulated absences')
            ->assertViewHas('enrollments', fn ($enrollments): bool => $enrollments->first()->consecutive_absences === 1
                && $enrollments->first()->drop_cycle_absence_count === 5.0)
            ->assertDontSee('Permanent-drop level reached');
    }

    public function test_single_long_absence_does_not_meet_the_attendance_count_threshold(): void
    {
        [$user, $faculty, $enrollment] = $this->createStudentEnrollment(5);
        AttendanceRecord::create([
            'enrollment_id' => $enrollment->enrollment_id,
            'recorded_by' => $faculty->faculty_id,
            'session_date' => '2026-10-05',
            'grading_period' => 'first_grading',
            'status' => 'absent',
            'hours_absent' => 5,
        ]);

        $response = $this->actingAs($user)->get(route('student.dashboard'));

        $response->assertDontSee('At least one drop threshold has been met')
            ->assertViewHas('enrollments', fn ($enrollments): bool => $enrollments->first()->drop_cycle_absence_count === 1.0
                && $enrollments->first()->absence_warning === null);
        $this->assertSame('enrolled', $enrollment->fresh()->status);
    }

    public function test_permanent_drop_threshold_uses_twenty_percent_of_weekly_hours_times_weeks_per_semester(): void
    {
        [$user, $faculty, $enrollment] = $this->createStudentEnrollment();
        $enrollment->course->update(['weeks_per_semester' => 20]);
        foreach ([
            ['2026-10-05', 'absent'],
            ['2026-10-07', 'present'],
            ['2026-10-12', 'absent'],
            ['2026-10-14', 'present'],
            ['2026-10-19', 'absent'],
            ['2026-10-21', 'present'],
            ['2026-10-26', 'absent'],
        ] as [$date, $status]) {
            AttendanceRecord::create([
                'enrollment_id' => $enrollment->enrollment_id,
                'recorded_by' => $faculty->faculty_id,
                'session_date' => $date,
                'grading_period' => 'first_grading',
                'status' => $status,
                'hours_absent' => $status === 'absent' ? 2.975 : null,
            ]);
        }

        $response = $this->actingAs($user)->get(route('student.dashboard'));

        $response->assertDontSee('Permanent-drop level reached')
            ->assertSee('ring-amber-500/60');
        $response->assertViewHas('enrollments', fn ($enrollments): bool => $enrollments->first()->absence_hours === 11.9
            && $enrollments->first()->maximum_absence_hours === 12.0);
        $this->assertSame('enrolled', $enrollment->fresh()->status);
    }

    public function test_dashboard_displays_all_attendance_logs_without_grading_period_sections(): void
    {
        [$user, $faculty, $enrollment] = $this->createStudentEnrollment();

        foreach ([
            ['2026-10-05', 'first_grading'],
            ['2026-10-07', 'midterms'],
            ['2026-10-09', null],
        ] as [$date, $gradingPeriod]) {
            AttendanceRecord::create([
                'enrollment_id' => $enrollment->enrollment_id,
                'recorded_by' => $faculty->faculty_id,
                'session_date' => $date,
                'grading_period' => $gradingPeriod,
                'status' => 'absent',
            ]);
        }

        $response = $this->actingAs($user)->get(route('student.dashboard'));

        $response->assertDontSee('First Grading');
        $response->assertDontSee('Midterms');
        $response->assertSee('Monday, Oct 5, 2026');
        $response->assertSee('Wednesday, Oct 7, 2026');
        $response->assertSee('Friday, Oct 9, 2026');
        $response->assertDontSee('Attendance without a grading period');
    }

    /**
     * @return array{User, FacultyMember, Enrollment}
     */
    private function createStudentEnrollment(int $hoursPerWeek = 3): array
    {
        $schoolYear = SchoolYear::create([
            'year_label' => '2026-2027',
            'semester' => '1st Semester',
            'start_date' => '2026-08-10',
            'end_date' => '2026-12-18',
            'is_archived' => false,
        ]);

        $facultyUser = User::factory()->faculty()->create();
        $faculty = FacultyMember::create([
            'user_id' => $facultyUser->user_id,
            'full_name' => 'Professor Example',
            'department' => 'School of Information Technology',
            'suppress_schedule_warnings' => false,
        ]);

        $studentUser = User::factory()->create([
            'role' => 'student',
            'email' => fake()->unique()->userName().'@s.ubaguio.edu',
        ]);
        $student = Student::create([
            'user_id' => $studentUser->user_id,
            'student_number' => fake()->unique()->numerify('2026-####'),
            'last_name' => 'Student',
            'first_name' => 'Example',
            'honorifics' => 'Mx.',
            'department' => 'School of Information Technology',
            'year_level' => 1,
            'program' => 'BSIT',
        ]);

        $course = Course::create([
            'faculty_id' => $faculty->faculty_id,
            'school_year_id' => $schoolYear->school_year_id,
            'subject_code' => 'CS 101',
            'course_name' => 'Introduction to Computing',
            'section' => 'CS1A',
            'hours_per_week' => $hoursPerWeek,
            'weeks_per_semester' => 18,
        ]);

        CourseSchedule::create([
            'course_id' => $course->course_id,
            'day_of_week' => 'Mon',
            'start_time' => '08:00:00',
            'end_time' => $hoursPerWeek === 5 ? '10:30:00' : '09:30:00',
        ]);
        CourseSchedule::create([
            'course_id' => $course->course_id,
            'day_of_week' => 'Wed',
            'start_time' => '08:00:00',
            'end_time' => $hoursPerWeek === 5 ? '10:30:00' : '09:30:00',
        ]);

        $enrollment = Enrollment::create([
            'student_id' => $student->student_id,
            'course_id' => $course->course_id,
            'status' => 'enrolled',
            'cycle_number' => 1,
        ]);

        return [$studentUser, $faculty, $enrollment];
    }
}
