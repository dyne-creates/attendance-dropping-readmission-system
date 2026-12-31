<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\DroppingTransaction;
use App\Models\Enrollment;
use App\Models\FacultyMember;
use App\Models\ReadmissionRequest;
use App\Models\SchoolYear;
use App\Models\Student;
use App\Models\User;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class FacultyAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private User $facultyUser;

    private FacultyMember $faculty;

    private Course $course;

    private Enrollment $enrollment;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $schoolYear = SchoolYear::create([
            'year_label' => '2025-2026',
            'semester' => '1st Semester',
            'start_date' => '2025-08-11',
            'end_date' => '2025-12-18',
            'is_archived' => false,
        ]);

        $this->facultyUser = User::factory()->faculty()->create([
            'name' => 'Prof. Alan Turing',
            'email' => 'aturing@e.ubaguio.edu',
        ]);

        $this->faculty = FacultyMember::create([
            'user_id' => $this->facultyUser->user_id,
            'full_name' => 'Prof. Alan Turing',
            'department' => 'School of Information Technology',
            'suppress_schedule_warnings' => false,
        ]);

        $this->course = Course::create([
            'faculty_id' => $this->faculty->faculty_id,
            'school_year_id' => $schoolYear->school_year_id,
            'subject_code' => 'CS 101',
            'course_name' => 'Introduction to Computing',
            'section' => 'CS1A',
            'hours_per_week' => 3,
            'weeks_per_semester' => 18,
        ]);

        CourseSchedule::create([
            'course_id' => $this->course->course_id,
            'day_of_week' => 'Mon',
            'start_time' => '08:30:00',
            'end_time' => '10:00:00',
            'room' => 'F-401',
        ]);

        CourseSchedule::create([
            'course_id' => $this->course->course_id,
            'day_of_week' => 'Wed',
            'start_time' => '08:30:00',
            'end_time' => '10:00:00',
            'room' => 'F-401',
        ]);

        $studentUser = User::factory()->create([
            'name' => 'John Doe',
            'email' => 'jdoe@s.ubaguio.edu',
            'role' => 'student',
        ]);

        $this->student = Student::create([
            'user_id' => $studentUser->user_id,
            'student_number' => '2025-0001',
            'last_name' => 'Doe',
            'first_name' => 'John',
            'honorifics' => 'Mr.',
            'department' => 'School of Information Technology',
            'year_level' => 1,
            'program' => 'BSCS',
        ]);

        $this->enrollment = Enrollment::create([
            'student_id' => $this->student->student_id,
            'course_id' => $this->course->course_id,
            'status' => 'enrolled',
            'cycle_number' => 1,
        ]);
    }

    public function test_faculty_can_view_attendance_dashboard(): void
    {
        $response = $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard'));

        $response->assertStatus(200);
        $response->assertSee('Attendance');
        $response->assertSee('CS 101');
        $response->assertSee('John Doe');
        $response->assertSee('Attendance records do not automatically drop students.');
        $response->assertSee('Add schedule slot');
        $response->assertDontSee('grading period');
        $response->assertDontSee('Attendance settings');
        $response->assertDontSee('Open Meeting View');
        $response->assertSee('CS 101 schedule:')
            ->assertSee('Import attendance file')
            ->assertSee('Drop threshold progress', false);
        $response->assertSee('@click="$dispatch(\'open-attendance-import\')"', false)
            ->assertSee('@open-attendance-import.window="showImportModal = true"', false);
        $response->assertSee(route('faculty.subjects'));
        $response->assertSee('Student status:')
            ->assertSee('Green: below the drop thresholds')
            ->assertSee('Yellow: approaching or meeting 3-consecutive or 5-accumulated absence threshold')
            ->assertSee('Red: 20% permanent-drop level or already dropped')
            ->assertSee('studentStatusOutline');
    }

    public function test_attendance_dashboard_offers_individual_view_and_removable_bulk_import_files(): void
    {
        $response = $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard'));

        $response->assertSee('Individual')
            ->assertSee('name="files[]"', false)
            ->assertSee('multiple', false)
            ->assertSee('attendanceFilePicker()', false)
            ->assertSee('Remove any file you do not want before uploading.');
    }

    public function test_overall_attendance_details_dropdown_stays_sticky_beside_drops(): void
    {
        $response = $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'tab' => 'overall',
            ]));

        $response->assertSee('Details')
            ->assertSee('View')
            ->assertSee('sticky right-0')
            ->assertSee('data-student-details-panel', false)
            ->assertSee('positionStudentDetails', false)
            ->assertSee('sticky right-24')
            ->assertSee('student details for John Doe')
            ->assertSee('No drop history recorded.');
    }

    public function test_faculty_dashboard_shows_current_osa_statuses_beside_student_names(): void
    {
        $osaStatuses = [
            [
                'name' => 'John Doe',
                'outcome' => ReadmissionRequest::OUTCOME_EXCUSED,
                'enrollment_status' => 'readmitted',
            ],
            [
                'name' => 'Jane Smith',
                'outcome' => ReadmissionRequest::OUTCOME_NOT_EXCUSED,
                'enrollment_status' => 'dropped',
                'has_pending_correction' => true,
            ],
            [
                'name' => 'Alex Brown',
                'outcome' => ReadmissionRequest::OUTCOME_REJECTED,
                'enrollment_status' => 'dropped',
            ],
            [
                'name' => 'Taylor Green',
                'outcome' => null,
                'enrollment_status' => 'dropped',
            ],
        ];

        foreach ($osaStatuses as $index => $osaStatus) {
            if ($index === 0) {
                $enrollment = $this->enrollment;
            } else {
                [$firstName, $lastName] = explode(' ', $osaStatus['name']);
                $studentUser = User::factory()->create([
                    'name' => $osaStatus['name'],
                    'email' => strtolower($firstName).'.'.strtolower($lastName).'@s.ubaguio.edu',
                    'role' => 'student',
                ]);
                $student = Student::create([
                    'user_id' => $studentUser->user_id,
                    'student_number' => '2025-000'.($index + 1),
                    'last_name' => $lastName,
                    'first_name' => $firstName,
                    'department' => 'School of Information Technology',
                    'year_level' => 1,
                    'program' => 'BSCS',
                ]);
                $enrollment = Enrollment::create([
                    'student_id' => $student->student_id,
                    'course_id' => $this->course->course_id,
                    'status' => $osaStatus['enrollment_status'],
                    'cycle_number' => 1,
                ]);
            }

            $enrollment->update(['status' => $osaStatus['enrollment_status']]);
            if ($osaStatus['outcome'] === null) {
                $previousDrop = DroppingTransaction::create([
                    'enrollment_id' => $enrollment->enrollment_id,
                    'dropped_by' => $this->faculty->faculty_id,
                    'absence_hours_at_drop' => 2,
                    'sequence_in_cycle' => 1,
                    'drop_date' => '2026-09-01',
                ]);
                ReadmissionRequest::create([
                    'drop_id' => $previousDrop->drop_id,
                    'attempt_number' => 1,
                    'reason_code' => 'other',
                    'reason_details' => 'Earlier excused readmission decision.',
                    'status' => 'approved',
                    'outcome' => ReadmissionRequest::OUTCOME_EXCUSED,
                    'processed_date' => '2026-09-02',
                ]);
            }

            $drop = DroppingTransaction::create([
                'enrollment_id' => $enrollment->enrollment_id,
                'dropped_by' => $this->faculty->faculty_id,
                'absence_hours_at_drop' => 2,
                'sequence_in_cycle' => $osaStatus['outcome'] === null ? 2 : 1,
                'drop_date' => '2026-10-01',
            ]);

            ReadmissionRequest::create([
                'drop_id' => $drop->drop_id,
                'attempt_number' => 1,
                'reason_code' => 'other',
                'reason_details' => 'Student readmission status test.',
                'status' => $osaStatus['outcome'] === ReadmissionRequest::OUTCOME_EXCUSED
                    ? 'approved'
                    : ($osaStatus['outcome'] === null ? 'pending' : 'rejected'),
                'outcome' => $osaStatus['outcome'],
                'processed_date' => $osaStatus['outcome'] === null ? null : '2026-10-02',
            ]);

            if ($osaStatus['has_pending_correction'] ?? false) {
                ReadmissionRequest::create([
                    'drop_id' => $drop->drop_id,
                    'attempt_number' => 2,
                    'reason_code' => 'other',
                    'reason_details' => 'Corrected request is awaiting review.',
                    'status' => 'pending',
                ]);
            }
        }

        $expectedStatuses = [
            '2025-0001' => 'Excused',
            '2025-0002' => 'Not excused',
            '2025-0003' => 'Rejected',
            '2025-0004' => 'Dropped',
        ];

        foreach (['meeting', 'overall'] as $tab) {
            $response = $this->actingAs($this->facultyUser)
                ->get(route('faculty.dashboard', [
                    'course_id' => $this->course->course_id,
                    'date' => '2026-10-05',
                    'tab' => $tab,
                ]));

            $response->assertViewHas('enrollmentRows', function ($rows) use ($expectedStatuses): bool {
                $actualStatuses = $rows->mapWithKeys(
                    fn (array $row): array => [$row['student']->student_number => $row['osa_status']]
                )->all();

                $attendanceEligibility = $rows->mapWithKeys(
                    fn (array $row): array => [$row['student']->student_number => $row['can_record_attendance']]
                )->all();
                $dropStatuses = $rows->mapWithKeys(
                    fn (array $row): array => [
                        $row['student']->student_number => $row['drop_history']
                            ->mapWithKeys(fn (array $drop): array => [$drop['sequence'] => $drop['status']])
                            ->all(),
                    ]
                )->all();

                $this->assertSame($expectedStatuses, array_intersect_key($actualStatuses, $expectedStatuses));
                $this->assertTrue($attendanceEligibility['2025-0002']);
                $this->assertFalse($attendanceEligibility['2025-0003']);
                $this->assertFalse($attendanceEligibility['2025-0004']);
                $this->assertSame([1 => 'Excused'], $dropStatuses['2025-0001']);
                $this->assertSame([1 => 'Not excused'], $dropStatuses['2025-0002']);
                $this->assertSame([1 => 'Rejected'], $dropStatuses['2025-0003']);
                $this->assertSame([1 => 'Excused', 2 => 'Pending'], $dropStatuses['2025-0004']);

                return true;
            });
            $response->assertSee('View student details')
                ->assertSee('Drop 1')
                ->assertSee('Excused')
                ->assertSee('Not excused')
                ->assertSee('Rejected')
                ->assertSee('Drop 2')
                ->assertSee('Pending');
        }
    }

    public function test_faculty_can_choose_a_subject_on_a_separate_page(): void
    {
        $otherFacultyUser = User::factory()->faculty()->create();
        $otherFaculty = FacultyMember::create([
            'user_id' => $otherFacultyUser->user_id,
            'full_name' => 'Other Faculty Member',
            'department' => 'School of Information Technology',
            'suppress_schedule_warnings' => false,
        ]);
        Course::create([
            'faculty_id' => $otherFaculty->faculty_id,
            'school_year_id' => $this->course->school_year_id,
            'subject_code' => 'BIO 202',
            'course_name' => 'Unassigned Biology',
            'section' => 'BIO2A',
            'hours_per_week' => 3,
            'weeks_per_semester' => 18,
        ]);

        $response = $this->actingAs($this->facultyUser)->get(route('faculty.subjects'));

        $response->assertOk();
        $response->assertSee('Class Lists');
        $response->assertSee('Introduction to Computing');
        $response->assertSee(route('faculty.dashboard', ['course_id' => $this->course->course_id]));
        $response->assertDontSee('Unassigned Biology');
        $response->assertDontSee('John Doe');
    }

    public function test_meeting_view_provides_student_search_and_attendance_filters(): void
    {
        $response = $this->actingAs($this->facultyUser)->get(route('faculty.dashboard', [
            'course_id' => $this->course->course_id,
            'tab' => 'meeting',
        ]));

        $response->assertSee('Filter')
            ->assertSee('Search students')
            ->assertSee('All students')
            ->assertSee('Unmarked')
            ->assertSee('meetingStudentMatches', false)
            ->assertSee('Details')
            ->assertSee('sticky right-0')
            ->assertSee('data-student-details-panel', false)
            ->assertSee('View student details for John Doe')
            ->assertSee('2025-0001')
            ->assertDontSee('Open Meeting View');
    }

    public function test_meeting_view_disables_attendance_entry_on_unscheduled_dates(): void
    {
        $response = $this->actingAs($this->facultyUser)->get(route('faculty.dashboard', [
            'course_id' => $this->course->course_id,
            'date' => '2026-10-09',
            'tab' => 'meeting',
        ]));

        $response->assertSee('No class is scheduled for this date. Attendance can only be recorded on scheduled class dates.')
            ->assertDontSee('Mark all as present')
            ->assertDontSee('Mark John Doe as present')
            ->assertDontSee('@click="markAll', false)
            ->assertDontSee('@click="markStudent', false);
    }

    public function test_overall_view_does_not_make_unscheduled_dates_editable(): void
    {
        $response = $this->actingAs($this->facultyUser)->get(route('faculty.dashboard', [
            'course_id' => $this->course->course_id,
            'date' => '2026-10-09',
            'tab' => 'overall',
        ]));

        $response->assertSee('No class is scheduled for the selected date.')
            ->assertDontSee('@click="openCellModal', false)
            ->assertSee('lg:right-[11rem]', false)
            ->assertSee('lg:sticky lg:right-[11rem]', false);
    }

    public function test_meeting_navigation_skips_unscheduled_days_and_disables_their_weekday_links(): void
    {
        $response = $this->actingAs($this->facultyUser)->get(route('faculty.dashboard', [
            'course_id' => $this->course->course_id,
            'date' => '2025-08-11',
        ]));

        $response->assertViewHas('prevDate', '2025-08-06')
            ->assertViewHas('nextDate', '2025-08-13')
            ->assertSee('aria-disabled="true"', false)
            ->assertSee('Tuesday, August 12, 2025 — no scheduled class')
            ->assertDontSee(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'date' => '2025-08-12',
                'tab' => 'meeting',
            ]), false);
    }

    public function test_faculty_can_browse_the_weekly_subject_schedule_and_jump_to_a_date(): void
    {
        $mondaySchedule = $this->course->schedules()->where('day_of_week', 'Mon')->firstOrFail();

        $response = $this->actingAs($this->facultyUser)->get(route('faculty.dashboard', [
            'course_id' => $this->course->course_id,
            'date' => '2025-08-13',
        ]));

        $response->assertSee('Weekly schedule · CS 101')
            ->assertSee('Aug 11, 2025 – Aug 17, 2025')
            ->assertSee('Jump to date')
            ->assertSee('changeScheduleCalendarMonth(-1)', false)
            ->assertSee('changeScheduleCalendarMonth(1)', false)
            ->assertSee('x-for="weekday in scheduleCalendarWeekdays"', false)
            ->assertSee('x-for="day in scheduleCalendarDays"', false)
            ->assertDontSee('x-show="!day.isScheduled"', false)
            ->assertSee('Only scheduled class days are shown.')
            ->assertSee('navigateAfterAttendanceUpdate(new URL($event.currentTarget.href, window.location.origin))', false)
            ->assertDontSee('name="date" value="2025-08-13"', false)
            ->assertSee(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'date' => '2025-08-13',
                'tab' => 'meeting',
            ]))
            ->assertDontSee(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'date' => '2025-08-12',
                'tab' => 'meeting',
            ]), false)
            ->assertSee(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'date' => '2025-08-11',
                'tab' => 'meeting',
                'schedule_id' => $mondaySchedule->schedule_id,
            ]))
            ->assertSee(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'date' => '2025-08-06',
                'tab' => 'meeting',
            ]))
            ->assertSee(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'date' => '2025-08-20',
                'tab' => 'meeting',
            ]));
    }

    public function test_attendance_import_uses_file_dates_and_meeting_actions_are_on_date_headers(): void
    {
        $mondaySchedule = $this->course->schedules()->where('day_of_week', 'Mon')->firstOrFail();
        AttendanceRecord::create([
            'enrollment_id' => $this->enrollment->enrollment_id,
            'recorded_by' => $this->faculty->faculty_id,
            'session_date' => '2025-08-10',
            'schedule_id' => null,
            'status' => 'present',
        ]);

        $response = $this->actingAs($this->facultyUser)->get(route('faculty.dashboard', [
            'course_id' => $this->course->course_id,
            'date' => '2025-08-11',
            'tab' => 'overall',
        ]));
        $wednesdaySchedule = $this->course->schedules()->where('day_of_week', 'Wed')->firstOrFail();

        $response->assertDontSee('Selected dated meeting');
        $response->assertDontSee('attendance-import-meeting');
        $response->assertSee('meeting dates as column headings');
        $response->assertSee('@contextmenu.prevent', false);
        $response->assertSee('Sort students');
        $response->assertSee('Mark all present');
        $response->assertSee('Clear marks');
        $response->assertSee('Delete meeting');
        $this->assertNotNull($mondaySchedule);
        $this->assertNotNull($wednesdaySchedule);
    }

    public function test_faculty_can_create_a_subject_with_a_schedule_slot(): void
    {
        $this->actingAs($this->facultyUser)
            ->get(route('faculty.courses.create'))
            ->assertSee('text-gray-900 dark:text-gray-900')
            ->assertSee("day_of_week: 'Mon'", false);

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.courses.store'), [
                'course_name' => 'New Subject',
                'subject_code' => 'CS 202',
                'section' => 'CS2A',
                'hours_per_week' => 3,
                'weeks_per_semester' => 18,
                'school_year_id' => $this->course->school_year_id,
                'schedules' => [
                    [
                        'day_of_week' => 'Mon',
                        'start_time' => '08:30',
                        'end_time' => '10:00',
                        'room' => 'CS-201',
                    ],
                ],
            ]);

        $response->assertRedirect(route('faculty.subjects'));
        $createdCourse = Course::where('subject_code', 'CS 202')->firstOrFail();
        $schedule = $createdCourse->schedules()->firstOrFail();

        $this->assertSame('Mon', $schedule->day_of_week);
        $this->assertSame('08:30', Carbon::parse($schedule->start_time)->format('H:i'));
        $this->assertSame('10:00', Carbon::parse($schedule->end_time)->format('H:i'));
        $this->assertSame('CS-201', $schedule->room);
    }

    public function test_subject_forms_cancel_to_the_subject_list_without_a_top_back_link(): void
    {
        $createResponse = $this->actingAs($this->facultyUser)
            ->get(route('faculty.courses.create'));

        $cancelLinkPattern = '/<a href="'.preg_quote(route('faculty.subjects'), '/').'"\s+class="btn btn-secondary">Cancel<\/a>/';

        $createResponse->assertSee('Cancel')
            ->assertDontSee('aria-label="Back to attendance"', false);
        $this->assertSame(1, preg_match($cancelLinkPattern, $createResponse->getContent()));

        $editResponse = $this->actingAs($this->facultyUser)
            ->get(route('faculty.courses.edit', $this->course));

        $editResponse->assertSee('Cancel')
            ->assertDontSee('aria-label="Back to attendance"', false);
        $this->assertSame(1, preg_match($cancelLinkPattern, $editResponse->getContent()));
    }

    public function test_subject_creation_rejects_duplicate_schedule_slots_but_allows_another_subject_to_share_a_time(): void
    {
        $duplicateSchedule = [
            'day_of_week' => 'Mon',
            'start_time' => '08:30',
            'end_time' => '10:00',
        ];

        $response = $this->actingAs($this->facultyUser)
            ->from(route('faculty.courses.create'))
            ->post(route('faculty.courses.store'), [
                'course_name' => 'Duplicate Subject',
                'subject_code' => 'CS 202',
                'section' => 'CS2A',
                'hours_per_week' => 3,
                'weeks_per_semester' => 18,
                'school_year_id' => $this->course->school_year_id,
                'schedules' => [
                    $duplicateSchedule + ['room' => 'CS-201'],
                    $duplicateSchedule + ['room' => 'CS-202'],
                ],
            ]);

        $response->assertRedirect(route('faculty.courses.create'));
        $response->assertSessionHasErrors('schedules.1.start_time');
        $this->assertDatabaseMissing('courses', ['subject_code' => 'CS 202']);
        $this->assertDatabaseCount('course_schedules', 2);

        $validResponse = $this->actingAs($this->facultyUser)
            ->post(route('faculty.courses.store'), [
                'course_name' => 'Another Subject',
                'subject_code' => 'CS 203',
                'section' => 'CS2B',
                'hours_per_week' => 3,
                'weeks_per_semester' => 18,
                'school_year_id' => $this->course->school_year_id,
                'schedules' => [$duplicateSchedule],
            ]);

        $validResponse->assertRedirect(route('faculty.subjects'));
        $this->assertDatabaseHas('course_schedules', [
            'course_id' => Course::where('subject_code', 'CS 203')->firstOrFail()->course_id,
            'day_of_week' => 'Mon',
        ]);
        $sharedTimeSchedule = Course::where('subject_code', 'CS 203')->firstOrFail()->schedules()->firstOrFail();
        $this->assertSame('08:30', Carbon::parse($sharedTimeSchedule->start_time)->format('H:i'));
        $this->assertSame('10:00', Carbon::parse($sharedTimeSchedule->end_time)->format('H:i'));
    }

    public function test_subject_creation_rejects_a_room_already_reserved_by_another_subject(): void
    {
        $response = $this->actingAs($this->facultyUser)
            ->from(route('faculty.courses.create'))
            ->post(route('faculty.courses.store'), [
                'course_name' => 'Room Conflict',
                'subject_code' => 'CS 204',
                'section' => 'CS2C',
                'hours_per_week' => 3,
                'weeks_per_semester' => 18,
                'school_year_id' => $this->course->school_year_id,
                'schedules' => [[
                    'day_of_week' => 'Mon',
                    'start_time' => '08:30',
                    'end_time' => '10:00',
                    'room' => ' f-401 ',
                ]],
            ]);

        $response->assertRedirect(route('faculty.courses.create'));
        $response->assertSessionHasErrors('schedules.0.room');
        $this->assertDatabaseMissing('courses', ['subject_code' => 'CS 204']);
        $this->assertDatabaseCount('course_schedules', 2);
    }

    public function test_subject_creation_allows_a_different_room_or_a_different_day_or_time(): void
    {
        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.courses.store'), [
                'course_name' => 'Available Room Slots',
                'subject_code' => 'CS 205',
                'section' => 'CS2D',
                'hours_per_week' => 3,
                'weeks_per_semester' => 18,
                'school_year_id' => $this->course->school_year_id,
                'schedules' => [
                    [
                        'day_of_week' => 'Mon',
                        'start_time' => '08:30',
                        'end_time' => '10:00',
                        'room' => 'F-402',
                    ],
                    [
                        'day_of_week' => 'Tue',
                        'start_time' => '08:30',
                        'end_time' => '10:00',
                        'room' => 'F-401',
                    ],
                    [
                        'day_of_week' => 'Mon',
                        'start_time' => '13:00',
                        'end_time' => '14:00',
                        'room' => 'F-401',
                    ],
                ],
            ]);

        $response->assertRedirect(route('faculty.subjects'));
        $this->assertSame(3, Course::where('subject_code', 'CS 205')->firstOrFail()->schedules()->count());
    }

    public function test_faculty_can_update_a_subject_and_returns_to_the_subject_list(): void
    {
        $response = $this->actingAs($this->facultyUser)
            ->put(route('faculty.courses.update', $this->course), [
                'course_name' => 'Updated Computing',
                'subject_code' => $this->course->subject_code,
                'section' => $this->course->section,
                'hours_per_week' => $this->course->hours_per_week,
                'weeks_per_semester' => $this->course->weeks_per_semester,
                'school_year_id' => $this->course->school_year_id,
                'schedules' => [
                    [
                        'day_of_week' => 'Mon',
                        'start_time' => '08:30',
                        'end_time' => '10:00',
                        'room' => 'F-401',
                    ],
                    [
                        'day_of_week' => 'Wed',
                        'start_time' => '08:30',
                        'end_time' => '10:00',
                        'room' => 'F-401',
                    ],
                ],
            ]);

        $response->assertRedirect(route('faculty.subjects'))
            ->assertSessionHas('success', "Class list '{$this->course->subject_code}' updated successfully.");
        $this->assertDatabaseHas('courses', [
            'course_id' => $this->course->course_id,
            'course_name' => 'Updated Computing',
        ]);
        $this->assertDatabaseCount('course_schedules', 2);
    }

    public function test_subject_update_rejects_duplicate_schedule_slots(): void
    {
        $duplicateSchedule = [
            'day_of_week' => 'Tue',
            'start_time' => '08:30',
            'end_time' => '10:00',
        ];

        $response = $this->actingAs($this->facultyUser)
            ->from(route('faculty.courses.edit', $this->course))
            ->put(route('faculty.courses.update', $this->course), [
                'course_name' => $this->course->course_name,
                'subject_code' => $this->course->subject_code,
                'section' => $this->course->section,
                'hours_per_week' => $this->course->hours_per_week,
                'weeks_per_semester' => $this->course->weeks_per_semester,
                'school_year_id' => $this->course->school_year_id,
                'schedules' => [$duplicateSchedule, $duplicateSchedule],
            ]);

        $response->assertRedirect(route('faculty.courses.edit', $this->course));
        $response->assertSessionHasErrors('schedules.1.start_time');
        $this->assertSame(2, $this->course->schedules()->count());
        $this->assertDatabaseHas('course_schedules', [
            'course_id' => $this->course->course_id,
            'day_of_week' => 'Mon',
        ]);
    }

    public function test_subject_update_rejects_a_room_reserved_by_another_subject(): void
    {
        $otherCourse = Course::create([
            'faculty_id' => $this->faculty->faculty_id,
            'school_year_id' => $this->course->school_year_id,
            'subject_code' => 'CS 206',
            'course_name' => 'Existing Room Reservation',
            'section' => 'CS2E',
            'hours_per_week' => 3,
            'weeks_per_semester' => 18,
        ]);

        CourseSchedule::create([
            'course_id' => $otherCourse->course_id,
            'day_of_week' => 'Tue',
            'start_time' => '08:30:00',
            'end_time' => '10:00:00',
            'room' => 'F-401',
        ]);

        $response = $this->actingAs($this->facultyUser)
            ->from(route('faculty.courses.edit', $this->course))
            ->put(route('faculty.courses.update', $this->course), [
                'course_name' => $this->course->course_name,
                'subject_code' => $this->course->subject_code,
                'section' => $this->course->section,
                'hours_per_week' => $this->course->hours_per_week,
                'weeks_per_semester' => $this->course->weeks_per_semester,
                'school_year_id' => $this->course->school_year_id,
                'schedules' => [[
                    'day_of_week' => 'Tue',
                    'start_time' => '08:30',
                    'end_time' => '10:00',
                    'room' => 'F-401',
                ]],
            ]);

        $response->assertRedirect(route('faculty.courses.edit', $this->course));
        $response->assertSessionHasErrors('schedules.0.room');
        $this->assertSame(2, $this->course->schedules()->count());
    }

    public function test_faculty_can_add_a_schedule_slot_without_replacing_existing_slots(): void
    {
        $this->actingAs($this->facultyUser)
            ->get(route('faculty.courses.schedules.create', $this->course))
            ->assertSee('Add schedule slot')
            ->assertSee('Existing slots will be preserved.');

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.courses.schedules.store', $this->course), [
                'day_of_week' => 'Fri',
                'start_time' => '13:00',
                'end_time' => '14:30',
                'room' => 'F-402',
            ]);

        $response->assertRedirect(route('faculty.dashboard', [
            'course_id' => $this->course->course_id,
            'tab' => 'meeting',
        ]));
        $this->assertDatabaseHas('course_schedules', [
            'course_id' => $this->course->course_id,
            'day_of_week' => 'Fri',
            'room' => 'F-402',
        ]);
        $addedSchedule = $this->course->schedules()->where('day_of_week', 'Fri')->firstOrFail();
        $this->assertSame('13:00', Carbon::parse($addedSchedule->start_time)->format('H:i'));
        $this->assertSame('14:30', Carbon::parse($addedSchedule->end_time)->format('H:i'));
        $this->assertSame(3, $this->course->schedules()->count());
    }

    public function test_faculty_cannot_add_a_schedule_slot_to_another_facultys_subject(): void
    {
        $otherFacultyUser = User::factory()->faculty()->create();
        $otherFaculty = FacultyMember::create([
            'user_id' => $otherFacultyUser->user_id,
            'full_name' => 'Another Professor',
            'department' => 'School of Information Technology',
            'suppress_schedule_warnings' => false,
        ]);
        $otherCourse = Course::create([
            'faculty_id' => $otherFaculty->faculty_id,
            'school_year_id' => $this->course->school_year_id,
            'subject_code' => 'CS 303',
            'course_name' => 'Another Subject',
            'section' => 'CS3A',
            'hours_per_week' => 3,
            'weeks_per_semester' => 18,
        ]);

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.courses.schedules.store', $otherCourse), [
                'day_of_week' => 'Fri',
                'start_time' => '13:00',
                'end_time' => '14:30',
            ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('course_schedules', [
            'course_id' => $otherCourse->course_id,
            'day_of_week' => 'Fri',
        ]);
    }

    public function test_schedule_slot_rejects_a_full_day_name_instead_of_the_supported_abbreviation(): void
    {
        $response = $this->actingAs($this->facultyUser)
            ->from(route('faculty.courses.schedules.create', $this->course))
            ->post(route('faculty.courses.schedules.store', $this->course), [
                'day_of_week' => 'Friday',
                'start_time' => '13:00',
                'end_time' => '14:30',
            ]);

        $response->assertRedirect(route('faculty.courses.schedules.create', $this->course));
        $response->assertSessionHasErrors('day_of_week');
        $this->assertSame(2, $this->course->schedules()->count());
    }

    public function test_schedule_slot_cannot_duplicate_an_existing_day_and_time_for_the_same_subject(): void
    {
        $response = $this->actingAs($this->facultyUser)
            ->from(route('faculty.courses.schedules.create', $this->course))
            ->post(route('faculty.courses.schedules.store', $this->course), [
                'day_of_week' => 'Mon',
                'start_time' => '08:30',
                'end_time' => '10:00',
                'room' => 'Different room does not make a different slot',
            ]);

        $response->assertRedirect(route('faculty.courses.schedules.create', $this->course));
        $response->assertSessionHasErrors('start_time');
        $this->assertSame(2, $this->course->schedules()->count());
    }

    public function test_schedule_slot_rejects_a_room_reserved_by_another_subject(): void
    {
        $otherCourse = Course::create([
            'faculty_id' => $this->faculty->faculty_id,
            'school_year_id' => $this->course->school_year_id,
            'subject_code' => 'CS 207',
            'course_name' => 'Another Subject',
            'section' => 'CS2F',
            'hours_per_week' => 3,
            'weeks_per_semester' => 18,
        ]);

        $response = $this->actingAs($this->facultyUser)
            ->from(route('faculty.courses.schedules.create', $otherCourse))
            ->post(route('faculty.courses.schedules.store', $otherCourse), [
                'day_of_week' => 'Mon',
                'start_time' => '08:30',
                'end_time' => '10:00',
                'room' => 'F-401',
            ]);

        $response->assertRedirect(route('faculty.courses.schedules.create', $otherCourse));
        $response->assertSessionHasErrors('room');
        $this->assertSame(0, $otherCourse->schedules()->count());
    }

    public function test_database_rejects_duplicate_schedule_slots_for_the_same_subject(): void
    {
        $this->expectException(QueryException::class);

        CourseSchedule::create([
            'course_id' => $this->course->course_id,
            'day_of_week' => 'Mon',
            'start_time' => '08:30:00',
            'end_time' => '10:00:00',
            'room' => 'Different room',
        ]);
    }

    public function test_database_rejects_an_exact_room_and_time_reservation_for_another_subject(): void
    {
        $otherCourse = Course::create([
            'faculty_id' => $this->faculty->faculty_id,
            'school_year_id' => $this->course->school_year_id,
            'subject_code' => 'CS 208',
            'course_name' => 'Another Subject',
            'section' => 'CS2G',
            'hours_per_week' => 3,
            'weeks_per_semester' => 18,
        ]);

        $this->expectException(QueryException::class);

        CourseSchedule::create([
            'course_id' => $otherCourse->course_id,
            'day_of_week' => 'Mon',
            'start_time' => '08:30:00',
            'end_time' => '10:00:00',
            'room' => ' f-401 ',
        ]);
    }

    public function test_student_cannot_access_faculty_dashboard(): void
    {
        $studentUser = $this->student->user;

        $response = $this->actingAs($studentUser)
            ->get(route('faculty.dashboard'));

        $response->assertRedirect(route('student.dashboard'));
    }

    public function test_faculty_can_record_attendance_for_session(): void
    {
        // Monday date
        $mondayDate = '2026-10-05';

        $payload = [
            'course_id' => $this->course->course_id,
            'session_date' => $mondayDate,
            'grading_period' => 'first_grading',
            'attendance' => [
                [
                    'enrollment_id' => $this->enrollment->enrollment_id,
                    'status' => 'present',
                    'remarks' => 'On time and engaged',
                ],
            ],
        ];

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.store'), $payload);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $record = AttendanceRecord::where('enrollment_id', $this->enrollment->enrollment_id)
            ->whereDate('session_date', $mondayDate)
            ->first();

        $this->assertNotNull($record);
        $this->assertEquals($this->faculty->faculty_id, $record->recorded_by);
        $this->assertEquals('present', $record->status);
        $this->assertNull($record->grading_period);
        $this->assertEquals('On time and engaged', $record->remarks);
        $this->assertFalse((bool) $record->is_out_of_schedule);
    }

    public function test_faculty_cannot_record_bulk_attendance_for_an_enrollment_in_another_course(): void
    {
        $otherFacultyUser = User::factory()->faculty()->create();
        $otherFaculty = FacultyMember::create([
            'user_id' => $otherFacultyUser->user_id,
            'full_name' => 'Prof. Other Instructor',
            'department' => 'School of Information Technology',
            'suppress_schedule_warnings' => false,
        ]);
        $otherCourse = Course::create([
            'faculty_id' => $otherFaculty->faculty_id,
            'school_year_id' => $this->course->school_year_id,
            'subject_code' => 'CS 102',
            'course_name' => 'Data Structures',
            'section' => 'CS1B',
            'hours_per_week' => 3,
            'weeks_per_semester' => 18,
        ]);
        $otherStudentUser = User::factory()->create([
            'name' => 'Jane Smith',
            'email' => 'jsmith@s.ubaguio.edu',
            'role' => 'student',
        ]);
        $otherStudent = Student::create([
            'user_id' => $otherStudentUser->user_id,
            'student_number' => '2025-0002',
            'last_name' => 'Smith',
            'first_name' => 'Jane',
            'department' => 'School of Information Technology',
            'year_level' => 1,
            'program' => 'BSCS',
        ]);
        $otherEnrollment = Enrollment::create([
            'student_id' => $otherStudent->student_id,
            'course_id' => $otherCourse->course_id,
            'status' => 'enrolled',
            'cycle_number' => 1,
        ]);
        AttendanceRecord::create([
            'enrollment_id' => $otherEnrollment->enrollment_id,
            'recorded_by' => $otherFaculty->faculty_id,
            'session_date' => '2026-10-05',
            'status' => 'present',
            'hours_absent' => null,
            'is_out_of_schedule' => false,
        ]);

        $response = $this->actingAs($this->facultyUser)
            ->from(route('faculty.dashboard'))
            ->post(route('faculty.attendance.store'), [
                'course_id' => $this->course->course_id,
                'session_date' => '2026-10-05',
                'attendance' => [
                    [
                        'enrollment_id' => $this->enrollment->enrollment_id,
                        'status' => 'absent',
                    ],
                    [
                        'enrollment_id' => $otherEnrollment->enrollment_id,
                        'status' => 'absent',
                    ],
                ],
            ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('attendance');
        $this->assertDatabaseMissing('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2026-10-05',
        ]);
        $this->assertDatabaseHas('attendance_records', [
            'enrollment_id' => $otherEnrollment->enrollment_id,
            'session_date' => '2026-10-05 00:00:00',
            'recorded_by' => $otherFaculty->faculty_id,
            'status' => 'present',
        ]);
    }

    public function test_attendance_recording_does_not_require_a_grading_period(): void
    {
        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.store'), [
                'course_id' => $this->course->course_id,
                'session_date' => '2026-10-05',
                'attendance' => [
                    [
                        'enrollment_id' => $this->enrollment->enrollment_id,
                        'status' => 'present',
                    ],
                ],
            ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2026-10-05 00:00:00',
            'status' => 'present',
            'grading_period' => null,
        ]);
    }

    public function test_faculty_cannot_record_attendance_on_an_unscheduled_day(): void
    {
        // Friday date (Course is Mon/Wed)
        $fridayDate = '2026-10-09';

        $response = $this->actingAs($this->facultyUser)
            ->postJson(route('faculty.attendance.store'), [
                'course_id' => $this->course->course_id,
                'session_date' => $fridayDate,
                'attendance' => [
                    [
                        'enrollment_id' => $this->enrollment->enrollment_id,
                        'status' => 'present',
                    ],
                ],
            ]);

        $response->assertUnprocessable()
            ->assertJsonPath('error', 'Attendance can only be recorded on scheduled class dates.');
        $this->assertDatabaseMissing('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => $fridayDate,
        ]);
    }

    public function test_faculty_cannot_record_single_attendance_on_an_unscheduled_day(): void
    {
        $response = $this->actingAs($this->facultyUser)
            ->postJson(route('faculty.attendance.record'), [
                'course_id' => $this->course->course_id,
                'enrollment_id' => $this->enrollment->enrollment_id,
                'session_date' => '2026-10-09',
                'status' => 'present',
            ]);

        $response->assertUnprocessable()
            ->assertJsonPath('error', 'Attendance can only be recorded on scheduled class dates.');
        $this->assertDatabaseMissing('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2026-10-09',
        ]);
    }

    public function test_faculty_cannot_record_attendance_for_a_schedule_on_the_wrong_day(): void
    {
        $mondaySchedule = $this->course->schedules()->where('day_of_week', 'Mon')->firstOrFail();

        $response = $this->actingAs($this->facultyUser)
            ->postJson(route('faculty.attendance.record'), [
                'course_id' => $this->course->course_id,
                'enrollment_id' => $this->enrollment->enrollment_id,
                'session_date' => '2026-10-09',
                'schedule_id' => $mondaySchedule->schedule_id,
                'status' => 'present',
            ]);

        $response->assertUnprocessable()
            ->assertJsonPath('error', 'The schedule does not match the meeting date.');
        $this->assertDatabaseMissing('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2026-10-09',
        ]);
    }

    public function test_recording_attendance_does_not_automatically_drop_a_student_after_many_absences(): void
    {
        // Record multiple absences that previously crossed the automatic-drop limit.
        for ($i = 1; $i <= 7; $i++) {
            $date = Carbon::parse('2026-08-10')->addWeeks($i)->toDateString();
            AttendanceRecord::create([
                'enrollment_id' => $this->enrollment->enrollment_id,
                'recorded_by' => $this->faculty->faculty_id,
                'session_date' => $date,
                'status' => 'absent',
                'is_out_of_schedule' => false,
            ]);
        }

        $this->assertEquals('enrolled', $this->enrollment->fresh()->status);

        // Record another absence through the attendance form.
        $eighthDate = Carbon::parse('2026-08-10')->addWeeks(8)->toDateString();
        $payload = [
            'course_id' => $this->course->course_id,
            'session_date' => $eighthDate,
            'grading_period' => 'first_grading',
            'attendance' => [
                [
                    'enrollment_id' => $this->enrollment->enrollment_id,
                    'status' => 'absent',
                    'remarks' => 'Eighth absence',
                ],
            ],
        ];

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.store'), $payload);

        $response->assertRedirect();
        $response->assertSessionMissing('dropped_alert');

        $this->assertEquals('enrolled', $this->enrollment->fresh()->status);
        $this->assertDatabaseMissing('dropping_transactions', [
            'enrollment_id' => $this->enrollment->enrollment_id,
        ]);
    }

    public function test_cannot_record_future_attendance_for_already_dropped_student(): void
    {
        $this->enrollment->update(['status' => 'dropped']);

        $futureDate = '2026-11-02';
        $payload = [
            'course_id' => $this->course->course_id,
            'session_date' => $futureDate,
            'grading_period' => 'first_grading',
            'attendance' => [
                [
                    'enrollment_id' => $this->enrollment->enrollment_id,
                    'status' => 'present',
                ],
            ],
        ];

        $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.store'), $payload);

        // Ensure record was NOT created because student is dropped
        $this->assertDatabaseMissing('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => $futureDate,
        ]);
    }

    public function test_dropped_students_are_disabled_until_readmission_is_processed(): void
    {
        $this->enrollment->update(['status' => 'dropped']);

        foreach (['meeting', 'overall'] as $tab) {
            $response = $this->actingAs($this->facultyUser)->get(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'date' => '2026-10-05',
                'tab' => $tab,
            ]));

            $row = $this->studentRowHtml($response->assertOk()->getContent(), $this->student->student_number);
            $attendanceAction = $tab === 'meeting' ? 'markStudent(' : 'openCellModal(';
            $this->assertStringContainsString('opacity-60', $row);
            $this->assertStringNotContainsString($attendanceAction, $row);
        }

        $this->createOsaProcessedDrop($this->enrollment, ReadmissionRequest::OUTCOME_NOT_EXCUSED);

        foreach (['meeting', 'overall'] as $tab) {
            $response = $this->actingAs($this->facultyUser)->get(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'date' => '2026-10-05',
                'tab' => $tab,
            ]));

            $row = $this->studentRowHtml($response->assertOk()->getContent(), $this->student->student_number);
            $attendanceAction = $tab === 'meeting' ? 'markStudent(' : 'openCellModal(';
            $this->assertStringNotContainsString('opacity-60', $row);
            $this->assertStringContainsString($attendanceAction, $row);
        }
    }

    public function test_faculty_can_record_bulk_attendance_after_osa_marks_latest_drop_not_excused(): void
    {
        $this->createOsaProcessedDrop($this->enrollment, ReadmissionRequest::OUTCOME_NOT_EXCUSED);

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.store'), [
                'course_id' => $this->course->course_id,
                'session_date' => '2026-10-05',
                'attendance' => [
                    [
                        'enrollment_id' => $this->enrollment->enrollment_id,
                        'status' => 'present',
                    ],
                ],
            ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2026-10-05 00:00:00',
            'status' => 'present',
        ]);
        $this->assertSame('dropped', $this->enrollment->fresh()->status);
    }

    public function test_faculty_can_record_single_attendance_after_osa_marks_latest_drop_not_excused(): void
    {
        $this->createOsaProcessedDrop($this->enrollment, ReadmissionRequest::OUTCOME_NOT_EXCUSED);
        $schedule = $this->course->schedules()->where('day_of_week', 'Mon')->firstOrFail();

        $response = $this->actingAs($this->facultyUser)
            ->postJson(route('faculty.attendance.record'), [
                'course_id' => $this->course->course_id,
                'enrollment_id' => $this->enrollment->enrollment_id,
                'session_date' => '2026-10-05',
                'schedule_id' => $schedule->schedule_id,
                'status' => 'present',
            ]);

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2026-10-05 00:00:00',
            'schedule_id' => $schedule->schedule_id,
            'status' => 'present',
        ]);
    }

    public function test_faculty_can_import_attendance_after_osa_marks_latest_drop_not_excused(): void
    {
        $this->createOsaProcessedDrop($this->enrollment, ReadmissionRequest::OUTCOME_NOT_EXCUSED);
        $csv = "student_number,2025-10-13\n2025-0001,P\n";

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.import'), [
                'course_id' => $this->course->course_id,
                'file' => UploadedFile::fake()->createWithContent('attendance.csv', $csv),
            ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2025-10-13 00:00:00',
            'status' => 'present',
        ]);
    }

    public function test_final_osa_rejection_does_not_unlock_attendance_for_dropped_student(): void
    {
        $this->createOsaProcessedDrop($this->enrollment, ReadmissionRequest::OUTCOME_REJECTED);

        $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.store'), [
                'course_id' => $this->course->course_id,
                'session_date' => '2026-10-05',
                'attendance' => [
                    [
                        'enrollment_id' => $this->enrollment->enrollment_id,
                        'status' => 'present',
                    ],
                ],
            ]);

        $this->assertDatabaseMissing('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2026-10-05 00:00:00',
        ]);
    }

    public function test_faculty_cannot_drop_student_before_attendance_count_thresholds(): void
    {
        AttendanceRecord::create([
            'enrollment_id' => $this->enrollment->enrollment_id,
            'recorded_by' => $this->faculty->faculty_id,
            'session_date' => '2026-10-05',
            'status' => 'absent',
            'hours_absent' => 2.99,
            'is_out_of_schedule' => false,
        ]);

        $response = $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', ['course_id' => $this->course->course_id]))
            ->assertViewHas('enrollmentRows', fn ($rows): bool => $rows->first()['is_drop_eligible'] === false);

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.enrollments.drop', $this->enrollment), [
                'instructor_reason' => 'The student has not reached the required absence threshold.',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('error', 'This drop is below the absence thresholds and requires explicit faculty confirmation.');
        $this->assertSame('enrolled', $this->enrollment->fresh()->status);
        $this->assertDatabaseMissing('dropping_transactions', [
            'enrollment_id' => $this->enrollment->enrollment_id,
        ]);
        $this->assertDatabaseMissing('notifications', [
            'student_id' => $this->student->student_id,
            'notification_type' => 'student_dropped',
        ]);
    }

    public function test_overall_percentage_tracks_absences_without_changing_the_semester_absence_threshold(): void
    {
        AttendanceRecord::create([
            'enrollment_id' => $this->enrollment->enrollment_id,
            'recorded_by' => $this->faculty->faculty_id,
            'session_date' => '2026-10-05',
            'status' => 'absent',
            'hours_absent' => 1.5,
            'is_out_of_schedule' => false,
        ]);

        $response = $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', ['course_id' => $this->course->course_id]));

        $response->assertViewHas('enrollmentRows', fn ($rows): bool => $rows->first()['overall_score'] === 86.11
            && $rows->first()['is_drop_eligible'] === false
            && $rows->first()['absence_percentage'] === 2.78
            && $rows->first()['maximum_absence_hours'] === 10.8
            && $rows->first()['maximum_absence_percentage'] === 20.0);
        $response->assertSeeText('Absent:');
        $this->assertSame('enrolled', $this->enrollment->fresh()->status);
    }

    public function test_ajax_attendance_update_reports_twenty_percent_of_semester_hours_times_weeks(): void
    {
        $absenceEntries = [
            ['2026-10-05', 1.5],
            ['2026-10-07', 1.5],
            ['2026-10-12', 1.5],
            ['2026-10-14', 1.5],
            ['2026-10-19', 1.5],
            ['2026-10-21', 1.5],
            ['2026-10-26', 1],
            ['2026-10-28', 1],
        ];

        foreach ($absenceEntries as [$date, $hoursAbsent]) {
            AttendanceRecord::create([
                'enrollment_id' => $this->enrollment->enrollment_id,
                'recorded_by' => $this->faculty->faculty_id,
                'schedule_id' => $this->course->schedules()
                    ->where('day_of_week', Carbon::parse($date)->format('D'))
                    ->value('schedule_id'),
                'session_date' => $date,
                'status' => 'absent',
                'hours_absent' => $hoursAbsent,
                'is_out_of_schedule' => false,
            ]);
        }

        $response = $this->actingAs($this->facultyUser)
            ->postJson(route('faculty.attendance.record'), [
                'course_id' => $this->course->course_id,
                'enrollment_id' => $this->enrollment->enrollment_id,
                'session_date' => '2026-11-02',
                'schedule_id' => $this->course->schedules()
                    ->where('day_of_week', 'Mon')
                    ->value('schedule_id'),
                'status' => 'present',
                'grading_period' => 'first_grading',
            ]);

        $response->assertOk()
            ->assertJsonPath('stats.absence_percentage', 20.37)
            ->assertJsonPath('stats.overall_score', 0)
            ->assertJsonPath('stats.maximum_absence_hours', 10.8)
            ->assertJsonPath('stats.drop_cycle_absence_count', 8)
            ->assertJsonPath('stats.maximum_absence_percentage', 20)
            ->assertJsonPath('stats.is_drop_eligible', true)
            ->assertJsonPath('stats.is_permanent_drop_eligible', true);
        $this->assertSame('enrolled', $this->enrollment->fresh()->status);
    }

    public function test_ajax_attendance_update_does_not_use_absence_hours_as_the_drop_count_threshold(): void
    {
        $response = $this->actingAs($this->facultyUser)
            ->postJson(route('faculty.attendance.record'), [
                'course_id' => $this->course->course_id,
                'enrollment_id' => $this->enrollment->enrollment_id,
                'session_date' => '2026-10-05',
                'status' => 'absent',
                'hours_absent' => 1.5,
                'grading_period' => 'first_grading',
            ]);

        $response->assertOk()
            ->assertJsonPath('stats.absent_hours', 1.5)
            ->assertJsonPath('stats.drop_cycle_absence_count', 1)
            ->assertJsonPath('stats.consecutive_absences', 1)
            ->assertJsonPath('stats.is_drop_eligible', false)
            ->assertJsonPath('stats.is_permanent_drop_eligible', false);
        $this->assertSame('enrolled', $this->enrollment->fresh()->status);
    }

    public function test_three_consecutive_absences_enable_faculty_drop_action(): void
    {
        foreach (['2026-10-05', '2026-10-07', '2026-10-12'] as $date) {
            AttendanceRecord::create([
                'enrollment_id' => $this->enrollment->enrollment_id,
                'recorded_by' => $this->faculty->faculty_id,
                'session_date' => $date,
                'status' => 'absent',
                'is_out_of_schedule' => false,
            ]);
        }

        $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', ['course_id' => $this->course->course_id]))
            ->assertViewHas('enrollmentRows', fn ($rows): bool => $rows->first()['drop_cycle_absence_count'] === 3.0
                && $rows->first()['consecutive_absences'] === 3
                && $rows->first()['is_drop_eligible']);

        $this->actingAs($this->facultyUser)
            ->post(route('faculty.enrollments.drop', $this->enrollment), [
                'instructor_reason' => 'The student reached three consecutive scheduled absences.',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('dropped', $this->enrollment->fresh()->status);
    }

    public function test_five_accumulated_absences_enable_faculty_drop_action(): void
    {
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
                'enrollment_id' => $this->enrollment->enrollment_id,
                'recorded_by' => $this->faculty->faculty_id,
                'session_date' => $date,
                'status' => $status,
                'is_out_of_schedule' => false,
            ]);
        }

        $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', ['course_id' => $this->course->course_id]))
            ->assertViewHas('enrollmentRows', fn ($rows): bool => $rows->first()['drop_cycle_absence_count'] === 5.0
                && $rows->first()['consecutive_absences'] === 1
                && $rows->first()['is_drop_eligible']);

        $this->actingAs($this->facultyUser)
            ->post(route('faculty.enrollments.drop', $this->enrollment), [
                'instructor_reason' => 'The student reached five accumulated absences.',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('dropped', $this->enrollment->fresh()->status);
        $this->assertDatabaseHas('dropping_transactions', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'dropped_by' => $this->faculty->faculty_id,
            'drop_type' => DroppingTransaction::TYPE_WEEKLY_HOURS,
            'instructor_reason' => 'The student reached five accumulated absences.',
        ]);
        $this->assertDatabaseHas('notifications', [
            'student_id' => $this->student->student_id,
            'notification_type' => 'student_dropped',
        ]);
    }

    public function test_three_lates_count_as_one_absence_and_fifteen_lates_reach_the_drop_threshold(): void
    {
        $this->course->update(['hours_per_week' => 5]);
        $this->course->schedules()->update(['end_time' => '11:00:00']);
        $scheduleIds = $this->course->schedules()->orderBy('schedule_id')->pluck('schedule_id')->all();
        $lateDates = [
            '2026-10-05',
            '2026-10-07',
            '2026-10-12',
            '2026-10-14',
            '2026-10-19',
            '2026-10-21',
            '2026-10-26',
            '2026-10-28',
            '2026-11-02',
            '2026-11-04',
            '2026-11-09',
            '2026-11-11',
            '2026-11-16',
            '2026-11-18',
            '2026-11-23',
        ];

        foreach (array_slice($lateDates, 0, 3) as $index => $date) {
            AttendanceRecord::create([
                'enrollment_id' => $this->enrollment->enrollment_id,
                'recorded_by' => $this->faculty->faculty_id,
                'schedule_id' => $scheduleIds[$index % count($scheduleIds)],
                'session_date' => $date,
                'status' => 'late',
            ]);
        }

        $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', ['course_id' => $this->course->course_id]))
            ->assertViewHas('enrollmentRows', function ($rows): bool {
                $this->assertSame(2.5, $rows->first()['absent_hours']);
                $this->assertSame(86.11, $rows->first()['overall_score']);
                $this->assertSame(1.0, $rows->first()['drop_cycle_absence_count']);
                $this->assertFalse($rows->first()['is_drop_eligible']);

                return true;
            });

        foreach (array_slice($lateDates, 3) as $index => $date) {
            AttendanceRecord::create([
                'enrollment_id' => $this->enrollment->enrollment_id,
                'recorded_by' => $this->faculty->faculty_id,
                'schedule_id' => $scheduleIds[($index + 1) % count($scheduleIds)],
                'session_date' => $date,
                'status' => 'late',
            ]);
        }

        $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', ['course_id' => $this->course->course_id]))
            ->assertViewHas('enrollmentRows', function ($rows): bool {
                $this->assertSame(12.5, $rows->first()['absent_hours']);
                $this->assertSame(30.56, $rows->first()['overall_score']);
                $this->assertSame(5.0, $rows->first()['drop_cycle_absence_count']);
                $this->assertSame(0, $rows->first()['consecutive_absences']);
                $this->assertTrue($rows->first()['is_drop_eligible']);

                return true;
            });

        $this->actingAs($this->facultyUser)
            ->post(route('faculty.enrollments.drop', $this->enrollment), [
                'instructor_reason' => 'The student accumulated five absence-equivalents from late marks.',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('dropped', $this->enrollment->fresh()->status);
        $this->assertDatabaseHas('dropping_transactions', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'drop_type' => DroppingTransaction::TYPE_WEEKLY_HOURS,
            'absence_hours_at_drop' => 12.5,
        ]);
    }

    public function test_faculty_can_refer_student_for_another_drop_after_osa_marks_previous_drop_not_excused(): void
    {
        $this->createOsaProcessedDrop($this->enrollment, ReadmissionRequest::OUTCOME_NOT_EXCUSED);
        $this->createOsaProcessedDrop($this->enrollment, ReadmissionRequest::OUTCOME_NOT_EXCUSED);
        foreach (['2026-10-05', '2026-10-07', '2026-10-12'] as $date) {
            AttendanceRecord::create([
                'enrollment_id' => $this->enrollment->enrollment_id,
                'recorded_by' => $this->faculty->faculty_id,
                'session_date' => $date,
                'status' => 'absent',
                'is_out_of_schedule' => false,
            ]);
        }

        $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'date' => '2026-10-05',
                'tab' => 'meeting',
            ]))
            ->assertViewHas('enrollmentRows', fn ($rows): bool => $rows->first()['drop_count'] === 2
                && $rows->first()['is_drop_eligible']);

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.enrollments.drop', $this->enrollment), [
                'instructor_reason' => 'The student reached three consecutive scheduled absences.',
            ]);

        $response->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('dropping_transactions', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'sequence_in_cycle' => 3,
            'drop_type' => DroppingTransaction::TYPE_WEEKLY_HOURS,
        ]);
        $this->assertSame(3, $this->enrollment->droppingTransactions()->count());
    }

    public function test_faculty_cannot_refer_student_for_another_drop_after_osa_final_rejection(): void
    {
        $this->createOsaProcessedDrop($this->enrollment, ReadmissionRequest::OUTCOME_REJECTED);
        AttendanceRecord::create([
            'enrollment_id' => $this->enrollment->enrollment_id,
            'recorded_by' => $this->faculty->faculty_id,
            'session_date' => '2026-10-05',
            'status' => 'absent',
            'hours_absent' => 10.8,
            'is_out_of_schedule' => false,
        ]);

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.enrollments.drop', $this->enrollment));

        $response->assertRedirect()->assertSessionHas('info', 'This student is already marked as dropped.');
        $this->assertSame(1, $this->enrollment->droppingTransactions()->count());
    }

    public function test_faculty_can_refer_student_to_osa_for_a_circumstance_below_the_absence_threshold(): void
    {
        $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', ['course_id' => $this->course->course_id]))
            ->assertDontSee('Drop student for a reason');

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.enrollments.drop', $this->enrollment), [
                'drop_confirmed' => true,
                'referral_type' => 'circumstance',
                'instructor_reason' => 'The student has a personal circumstance requiring OSA support.',
            ]);

        $response->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame('dropped', $this->enrollment->fresh()->status);
        $this->assertDatabaseHas('dropping_transactions', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'dropped_by' => $this->faculty->faculty_id,
            'absence_hours_at_drop' => 0,
            'drop_type' => DroppingTransaction::TYPE_INSTRUCTOR_REFERRAL,
            'instructor_reason' => 'The student has a personal circumstance requiring OSA support.',
        ]);

        $osaUser = User::factory()->osaStaff()->create();
        $this->actingAs($osaUser)
            ->get(route('osa.archive.drops'))
            ->assertSee('Faculty referral')
            ->assertSee('The student has a personal circumstance requiring OSA support.');
    }

    public function test_faculty_cannot_submit_a_circumstance_referral_without_a_reason(): void
    {
        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.enrollments.drop', $this->enrollment), [
                'referral_type' => 'circumstance',
                'instructor_reason' => '',
            ]);

        $response->assertSessionHasErrors('instructor_reason');
        $this->assertSame('enrolled', $this->enrollment->fresh()->status);
        $this->assertDatabaseMissing('dropping_transactions', [
            'enrollment_id' => $this->enrollment->enrollment_id,
        ]);
    }

    public function test_faculty_cannot_drop_at_the_absence_threshold_without_a_reason(): void
    {
        AttendanceRecord::create([
            'enrollment_id' => $this->enrollment->enrollment_id,
            'recorded_by' => $this->faculty->faculty_id,
            'session_date' => '2026-10-05',
            'status' => 'absent',
            'hours_absent' => 3,
            'is_out_of_schedule' => false,
        ]);

        $this->actingAs($this->facultyUser)
            ->post(route('faculty.enrollments.drop', $this->enrollment))
            ->assertSessionHasErrors('instructor_reason');

        $this->assertSame('enrolled', $this->enrollment->fresh()->status);
        $this->assertDatabaseMissing('dropping_transactions', [
            'enrollment_id' => $this->enrollment->enrollment_id,
        ]);
    }

    public function test_faculty_cannot_submit_an_overlong_circumstance_referral_reason(): void
    {
        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.enrollments.drop', $this->enrollment), [
                'referral_type' => 'circumstance',
                'instructor_reason' => str_repeat('a', 1001),
            ]);

        $response->assertSessionHasErrors('instructor_reason');
        $this->assertSame('enrolled', $this->enrollment->fresh()->status);
        $this->assertDatabaseMissing('dropping_transactions', [
            'enrollment_id' => $this->enrollment->enrollment_id,
        ]);
    }

    public function test_faculty_marks_drop_as_permanent_at_twenty_percent_but_osa_can_review_readmission(): void
    {
        foreach ([
            ['2026-10-05', 1.5],
            ['2026-10-07', 1.5],
            ['2026-10-12', 1.5],
            ['2026-10-14', 1.5],
            ['2026-10-19', 1.5],
            ['2026-10-21', 1.5],
            ['2026-10-26', 1],
            ['2026-10-28', 1],
        ] as [$date, $hoursAbsent]) {
            AttendanceRecord::create([
                'enrollment_id' => $this->enrollment->enrollment_id,
                'recorded_by' => $this->faculty->faculty_id,
                'schedule_id' => $this->course->schedules()
                    ->where('day_of_week', Carbon::parse($date)->format('D'))
                    ->value('schedule_id'),
                'session_date' => $date,
                'status' => 'absent',
                'hours_absent' => $hoursAbsent,
                'is_out_of_schedule' => false,
            ]);
        }

        $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', ['course_id' => $this->course->course_id]))
            ->assertViewHas('enrollmentRows', fn ($rows): bool => $rows->first()['is_permanent_drop_eligible']
                && $rows->first()['maximum_absence_hours'] === 10.8);

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.enrollments.drop', $this->enrollment), [
                'instructor_reason' => 'The student reached the permanent absence threshold.',
            ]);

        $response->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame('dropped', $this->enrollment->fresh()->status);
        $this->assertDatabaseHas('dropping_transactions', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'drop_type' => DroppingTransaction::TYPE_PERMANENT,
        ]);

        $this->actingAs($this->student->user)
            ->get(route('student.readmissions.create', $this->enrollment))
            ->assertSee('OSA may still review and approve your readmission request.');
    }

    public function test_overall_and_meeting_views_share_attendance_per_schedule_slot(): void
    {
        $secondSlot = CourseSchedule::create([
            'course_id' => $this->course->course_id,
            'day_of_week' => 'Mon',
            'start_time' => '10:30:00',
            'end_time' => '12:00:00',
            'room' => 'F-402',
        ]);
        $firstSlot = $this->course->schedules()->where('start_time', '08:30:00')->firstOrFail();
        $sessionDate = '2026-10-05';

        $this->actingAs($this->facultyUser)
            ->postJson(route('faculty.attendance.record'), [
                'course_id' => $this->course->course_id,
                'enrollment_id' => $this->enrollment->enrollment_id,
                'session_date' => $sessionDate,
                'schedule_id' => $firstSlot->schedule_id,
                'status' => 'present',
                'grading_period' => 'first_grading',
            ])
            ->assertOk();

        $this->actingAs($this->facultyUser)
            ->postJson(route('faculty.attendance.record'), [
                'course_id' => $this->course->course_id,
                'enrollment_id' => $this->enrollment->enrollment_id,
                'session_date' => $sessionDate,
                'schedule_id' => $firstSlot->schedule_id,
                'status' => 'late',
                'grading_period' => 'first_grading',
            ])
            ->assertOk()
            ->assertJsonPath('record.status', 'late');

        $this->actingAs($this->facultyUser)
            ->postJson(route('faculty.attendance.record'), [
                'course_id' => $this->course->course_id,
                'enrollment_id' => $this->enrollment->enrollment_id,
                'session_date' => $sessionDate,
                'schedule_id' => $secondSlot->schedule_id,
                'status' => 'absent',
                'hours_absent' => 1.5,
                'grading_period' => 'first_grading',
            ])
            ->assertOk()
            ->assertJsonPath('record.status', 'absent');

        $this->assertSame(2, AttendanceRecord::where('enrollment_id', $this->enrollment->enrollment_id)
            ->whereDate('session_date', $sessionDate)
            ->count());
        $this->assertSame('late', AttendanceRecord::where('enrollment_id', $this->enrollment->enrollment_id)
            ->whereDate('session_date', $sessionDate)
            ->where('schedule_id', $firstSlot->schedule_id)
            ->firstOrFail()
            ->status);

        $overallResponse = $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'date' => $sessionDate,
                'tab' => 'overall',
            ]));
        $overallResponse->assertSee('bb-cell-late');
        $overallResponse->assertSee('cell-'.$this->enrollment->enrollment_id.'-'.$sessionDate.'-'.$firstSlot->schedule_id);
        $overallResponse->assertSee('cell-'.$this->enrollment->enrollment_id.'-'.$sessionDate.'-'.$secondSlot->schedule_id);

        $meetingResponse = $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'date' => $sessionDate,
                'schedule_id' => $firstSlot->schedule_id,
                'tab' => 'meeting',
            ]));
        $meetingResponse->assertViewHas('enrollmentRows', fn ($rows): bool => $rows->first()['today_status'] === 'late');

        $secondMeetingResponse = $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'date' => $sessionDate,
                'schedule_id' => $secondSlot->schedule_id,
                'tab' => 'meeting',
            ]));
        $secondMeetingResponse->assertViewHas('enrollmentRows', fn ($rows): bool => $rows->first()['today_status'] === 'absent');
    }

    public function test_overall_view_shows_drop_count_and_selected_meeting_actions(): void
    {
        DroppingTransaction::create([
            'enrollment_id' => $this->enrollment->enrollment_id,
            'dropped_by' => $this->faculty->faculty_id,
            'absence_hours_at_drop' => 2,
            'sequence_in_cycle' => 1,
            'drop_date' => '2026-10-01',
        ]);

        $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', [
                'course_id' => $this->course->course_id,
                'date' => '2026-10-05',
                'tab' => 'overall',
            ]))
            ->assertViewHas('enrollmentRows', fn ($rows): bool => $rows->first()['drop_count'] === 1)
            ->assertSee('Drops')
            ->assertSee('Mark all present')
            ->assertSee('Mark all absent')
            ->assertSee('Clear marks')
            ->assertSee('Exempt meeting')
            ->assertSee('Delete meeting');
    }

    public function test_faculty_dashboard_shows_each_drop_outcome_with_escalating_drop_indicator(): void
    {
        $janeEnrollment = $this->createDroppedEnrollmentWithHistory('Jane', 'Smith', '2025-0002', 2);
        $janeFirstDrop = $janeEnrollment->droppingTransactions()
            ->where('sequence_in_cycle', 1)
            ->firstOrFail();
        ReadmissionRequest::create([
            'drop_id' => $janeFirstDrop->drop_id,
            'attempt_number' => 2,
            'reason_code' => 'other',
            'reason_details' => 'I am submitting a corrected readmission application.',
            'status' => 'pending',
        ]);
        $this->createDroppedEnrollmentWithHistory('Alex', 'Brown', '2025-0003', 3);
        $this->createDroppedEnrollmentWithHistory('Taylor', 'Green', '2025-0004', 3, [
            ReadmissionRequest::OUTCOME_NOT_EXCUSED,
            ReadmissionRequest::OUTCOME_NOT_EXCUSED,
            ReadmissionRequest::OUTCOME_NOT_EXCUSED,
        ]);
        $this->createDroppedEnrollmentWithHistory('Morgan', 'Lee', '2025-0005', 3, [
            ReadmissionRequest::OUTCOME_NOT_EXCUSED,
            ReadmissionRequest::OUTCOME_NOT_EXCUSED,
            ReadmissionRequest::OUTCOME_EXCUSED,
        ]);
        $this->enrollment->update(['status' => 'dropped']);
        DroppingTransaction::create([
            'enrollment_id' => $this->enrollment->enrollment_id,
            'dropped_by' => $this->faculty->faculty_id,
            'absence_hours_at_drop' => 2,
            'sequence_in_cycle' => 1,
            'drop_date' => '2026-10-01',
        ]);

        foreach (['meeting', 'overall'] as $tab) {
            $response = $this->actingAs($this->facultyUser)
                ->get(route('faculty.dashboard', [
                    'course_id' => $this->course->course_id,
                    'date' => '2026-10-05',
                    'tab' => $tab,
                ]));

            $response->assertSee('aria-label="Dropped 1 time, 0 unexcused"', false)
                ->assertSee('aria-label="Dropped 2 times, 1 unexcused"', false)
                ->assertSee('aria-label="Dropped 3 times, 1 unexcused"', false)
                ->assertSee('aria-label="Dropped 3 times, 2 unexcused"', false)
                ->assertSee('aria-label="Dropped 3 times, 3 unexcused"', false)
                ->assertSee('bg-orange-500 dark:bg-orange-400', false)
                ->assertSee('bg-red-600 dark:bg-red-500', false)
                ->assertSee('bg-gray-200 dark:bg-gray-600', false)
                ->assertSee('&times;', false)
                ->assertSee('View student details')
                ->assertSee('Drop history')
                ->assertSee('Oct 1, 2026')
                ->assertSee('2.00 hours')
                ->assertSee('Drop type')
                ->assertSee('Awaiting student request')
                ->assertSee('must submit a readmission request before OSA review.')
                ->assertSee('Readmission application')
                ->assertSee('Submitted · Pending OSA review')
                ->assertSee('I am submitting a corrected readmission application.');

            if ($tab === 'overall') {
                $response->assertViewHas('enrollmentRows', function ($rows): bool {
                    $dropCounts = $rows->mapWithKeys(
                        fn (array $row): array => [$row['student']->student_number => $row['drop_count']]
                    )->all();
                    $unexcusedDropCounts = $rows->mapWithKeys(
                        fn (array $row): array => [$row['student']->student_number => $row['unexcused_drop_count']]
                    )->all();
                    $dropStatuses = $rows->mapWithKeys(
                        fn (array $row): array => [
                            $row['student']->student_number => $row['drop_history']
                                ->pluck('status')
                                ->all(),
                        ]
                    )->all();

                    $this->assertSame(1, $dropCounts['2025-0001']);
                    $this->assertSame(2, $dropCounts['2025-0002']);
                    $this->assertSame(3, $dropCounts['2025-0003']);
                    $this->assertSame(0, $unexcusedDropCounts['2025-0001']);
                    $this->assertSame(1, $unexcusedDropCounts['2025-0002']);
                    $this->assertSame(1, $unexcusedDropCounts['2025-0003']);
                    $this->assertSame(3, $dropCounts['2025-0004']);
                    $this->assertSame(3, $unexcusedDropCounts['2025-0004']);
                    $this->assertSame(['Awaiting student request'], $dropStatuses['2025-0001']);
                    $this->assertSame(['Excused', 'Not excused'], $dropStatuses['2025-0002']);
                    $this->assertSame(['Excused', 'Not excused', 'Rejected'], $dropStatuses['2025-0003']);

                    return true;
                });
            }
        }
    }

    public function test_faculty_can_clear_only_the_selected_dated_meeting_marks(): void
    {
        $mondaySchedule = $this->course->schedules()->where('day_of_week', 'Mon')->firstOrFail();
        $wednesdaySchedule = $this->course->schedules()->where('day_of_week', 'Wed')->firstOrFail();
        $mondayRecord = AttendanceRecord::create([
            'enrollment_id' => $this->enrollment->enrollment_id,
            'recorded_by' => $this->faculty->faculty_id,
            'session_date' => '2026-10-05',
            'schedule_id' => $mondaySchedule->schedule_id,
            'grading_period' => 'first_grading',
            'status' => 'present',
        ]);
        $wednesdayRecord = AttendanceRecord::create([
            'enrollment_id' => $this->enrollment->enrollment_id,
            'recorded_by' => $this->faculty->faculty_id,
            'session_date' => '2026-10-07',
            'schedule_id' => $wednesdaySchedule->schedule_id,
            'grading_period' => 'first_grading',
            'status' => 'absent',
            'hours_absent' => 1.5,
        ]);

        $this->actingAs($this->facultyUser)
            ->delete(route('faculty.attendance.meeting.clear'), [
                'course_id' => $this->course->course_id,
                'session_date' => '2026-10-05',
                'schedule_id' => $mondaySchedule->schedule_id,
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('attendance_records', ['attendance_id' => $mondayRecord->attendance_id]);
        $this->assertDatabaseHas('attendance_records', ['attendance_id' => $wednesdayRecord->attendance_id]);
        $this->assertDatabaseMissing('course_schedule_cancellations', [
            'schedule_id' => $mondaySchedule->schedule_id,
            'session_date' => '2026-10-05',
        ]);
    }

    public function test_deleting_a_dated_meeting_cancels_only_that_occurrence(): void
    {
        $schedule = $this->course->schedules()->where('day_of_week', 'Mon')->firstOrFail();
        $record = AttendanceRecord::create([
            'enrollment_id' => $this->enrollment->enrollment_id,
            'recorded_by' => $this->faculty->faculty_id,
            'session_date' => '2026-10-05',
            'schedule_id' => $schedule->schedule_id,
            'grading_period' => 'first_grading',
            'status' => 'present',
        ]);

        $this->actingAs($this->facultyUser)
            ->delete(route('faculty.attendance.meeting.delete'), [
                'course_id' => $this->course->course_id,
                'session_date' => '2026-10-05',
                'schedule_id' => $schedule->schedule_id,
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('attendance_records', ['attendance_id' => $record->attendance_id]);
        $this->assertDatabaseHas('course_schedule_cancellations', [
            'schedule_id' => $schedule->schedule_id,
            'session_date' => '2026-10-05',
            'cancelled_by' => $this->faculty->faculty_id,
        ]);
        $this->assertDatabaseCount('course_schedules', 2);

        $this->actingAs($this->facultyUser)
            ->postJson(route('faculty.attendance.record'), [
                'course_id' => $this->course->course_id,
                'enrollment_id' => $this->enrollment->enrollment_id,
                'session_date' => '2026-10-05',
                'schedule_id' => $schedule->schedule_id,
                'status' => 'present',
                'grading_period' => 'first_grading',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('attendance_records', 0);
    }

    public function test_student_attendance_history_endpoint_returns_json(): void
    {
        AttendanceRecord::create([
            'enrollment_id' => $this->enrollment->enrollment_id,
            'recorded_by' => $this->faculty->faculty_id,
            'session_date' => '2026-10-05',
            'status' => 'present',
            'remarks' => 'Active participation',
            'is_out_of_schedule' => false,
        ]);

        $response = $this->actingAs($this->facultyUser)
            ->getJson(route('faculty.enrollments.history', $this->enrollment));

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'student_name',
            'student_number',
            'course',
            'records' => [
                '*' => ['attendance_id', 'session_date', 'status', 'remarks', 'is_out_of_schedule'],
            ],
        ]);
        $response->assertJsonFragment([
            'status' => 'present',
            'remarks' => 'Active participation',
        ]);
    }

    public function test_faculty_can_record_excused_attendance_and_it_does_not_count_towards_absences(): void
    {
        $payload = [
            'course_id' => $this->course->course_id,
            'session_date' => '2026-10-05',
            'grading_period' => 'first_grading',
            'attendance' => [
                [
                    'enrollment_id' => $this->enrollment->enrollment_id,
                    'status' => 'excused',
                    'remarks' => 'Doctor consultation with medical cert',
                ],
            ],
        ];

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.store'), $payload);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $record = AttendanceRecord::where('enrollment_id', $this->enrollment->enrollment_id)
            ->whereDate('session_date', '2026-10-05')
            ->first();

        $this->assertNotNull($record);
        $this->assertEquals('excused', $record->status);
        $this->assertEquals('Doctor consultation with medical cert', $record->remarks);

        // Excused attendance does NOT contribute to absence hours
        $service = app(AttendanceService::class);
        $absenceHours = $service->calculateStudentAbsenceHours($this->enrollment->fresh());
        $this->assertEquals(0.0, $absenceHours);
    }

    public function test_faculty_can_record_absent_attendance_with_custom_hours_absent(): void
    {
        $payload = [
            'course_id' => $this->course->course_id,
            'session_date' => '2026-10-05',
            'grading_period' => 'first_grading',
            'attendance' => [
                [
                    'enrollment_id' => $this->enrollment->enrollment_id,
                    'status' => 'absent',
                    'hours_absent' => 2.5,
                    'remarks' => 'Left early after 30 mins',
                ],
            ],
        ];

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.store'), $payload);

        $response->assertRedirect();

        $record = AttendanceRecord::where('enrollment_id', $this->enrollment->enrollment_id)
            ->whereDate('session_date', '2026-10-05')
            ->first();

        $this->assertNotNull($record);
        $this->assertEquals('absent', $record->status);
        $this->assertEquals(2.5, $record->hours_absent);

        // Service uses the custom hours_absent
        $service = app(AttendanceService::class);
        $absenceHours = $service->calculateStudentAbsenceHours($this->enrollment->fresh());
        $this->assertEquals(2.5, $absenceHours);
    }

    public function test_faculty_can_record_single_attendance_via_json_endpoint(): void
    {
        $payload = [
            'course_id' => $this->course->course_id,
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2026-10-05',
            'status' => 'absent',
            'hours_absent' => 1.0,
            'remarks' => 'Partial absence',
            'grading_period' => 'first_grading',
        ];

        $response = $this->actingAs($this->facultyUser)
            ->postJson(route('faculty.attendance.record'), $payload);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'record' => [
                'status' => 'absent',
                'hours_absent' => 1.0,
                'remarks' => 'Partial absence',
            ],
        ]);

        $record = AttendanceRecord::where('enrollment_id', $this->enrollment->enrollment_id)
            ->whereDate('session_date', '2026-10-05')
            ->first();

        $this->assertNotNull($record);
        $this->assertEquals('absent', $record->status);
        $this->assertEquals(1.0, $record->hours_absent);
    }

    public function test_overall_score_is_the_remaining_allowable_absence_percentage(): void
    {
        $service = app(AttendanceService::class);

        $this->assertSame(100.0, $service->calculateOverallScore($this->course, 0.0));
        $this->assertSame(86.11, $service->calculateOverallScore($this->course, 1.5));
        $this->assertSame(0.0, $service->calculateOverallScore($this->course, 10.8));
        $this->assertSame(0.0, $service->calculateOverallScore($this->course, 12.0));
    }

    public function test_dashboard_displays_blackboard_overall_grid_and_pills(): void
    {
        AttendanceRecord::create([
            'enrollment_id' => $this->enrollment->enrollment_id,
            'recorded_by' => $this->faculty->faculty_id,
            'session_date' => '2026-10-05',
            'status' => 'present',
            'grading_period' => 'first_grading',
            'is_out_of_schedule' => false,
        ]);

        $response = $this->actingAs($this->facultyUser)
            ->get(route('faculty.dashboard', ['course_id' => $this->course->course_id, 'tab' => 'overall']));

        $response->assertStatus(200);
        $response->assertSee('Overall');
        $response->assertSee('100%');
        $response->assertSee('Present');
        $response->assertSee('bb-grid-table', false);
    }

    public function test_faculty_can_import_csv_attendance_using_letter_statuses(): void
    {
        $statuses = [$this->student->student_number => 'P'];
        foreach (['2025-0002' => 'A', '2025-0003' => 'L', '2025-0004' => 'E'] as $studentNumber => $status) {
            $studentUser = User::factory()->create([
                'name' => 'Student '.substr($studentNumber, -1),
                'email' => 'student'.substr($studentNumber, -1).'@s.ubaguio.edu',
                'role' => 'student',
            ]);
            $student = Student::create([
                'user_id' => $studentUser->user_id,
                'student_number' => $studentNumber,
                'last_name' => 'Student',
                'first_name' => substr($studentNumber, -1),
                'department' => 'School of Information Technology',
                'year_level' => 1,
                'program' => 'BSCS',
            ]);
            Enrollment::create([
                'student_id' => $student->student_id,
                'course_id' => $this->course->course_id,
                'status' => 'enrolled',
                'cycle_number' => 1,
            ]);
            $statuses[$studentNumber] = $status;
        }

        $csv = "student_number,2025-08-11\n";
        foreach ($statuses as $studentNumber => $status) {
            $csv .= "{$studentNumber},{$status}\n";
        }

        $response = $this->actingAs($this->facultyUser)->post(route('faculty.attendance.import'), [
            'course_id' => $this->course->course_id,
            'file' => UploadedFile::fake()->createWithContent('attendance.csv', $csv),
        ]);

        $response->assertRedirect(route('faculty.dashboard', [
            'course_id' => $this->course->course_id,
            'date' => '2025-08-11',
            'tab' => 'meeting',
        ]));
        $this->assertDatabaseCount('attendance_records', 4);
        foreach ($statuses as $studentNumber => $status) {
            $enrollment = Enrollment::where('course_id', $this->course->course_id)
                ->whereHas('student', fn ($query) => $query->where('student_number', $studentNumber))
                ->firstOrFail();
            $expectedStatus = match ($status) {
                'P' => 'present',
                'A' => 'absent',
                'L' => 'late',
                'E' => 'excused',
            };
            $this->assertDatabaseHas('attendance_records', [
                'enrollment_id' => $enrollment->enrollment_id,
                'session_date' => '2025-08-11 00:00:00',
                'status' => $expectedStatus,
                'recorded_by' => $this->faculty->faculty_id,
                'schedule_id' => $this->course->schedules()->where('day_of_week', 'Mon')->value('schedule_id'),
                'grading_period' => null,
            ]);
        }
    }

    public function test_faculty_can_bulk_import_attendance_files(): void
    {
        $mondayFile = UploadedFile::fake()->createWithContent(
            'monday-attendance.csv',
            "student_number,2025-08-11\n{$this->student->student_number},P\n",
        );
        $wednesdayFile = UploadedFile::fake()->createWithContent(
            'wednesday-attendance.csv',
            "student_number,2025-08-13\n{$this->student->student_number},A\n",
        );

        $response = $this->actingAs($this->facultyUser)->post(route('faculty.attendance.import'), [
            'course_id' => $this->course->course_id,
            'files' => [$mondayFile, $wednesdayFile],
        ]);

        $response->assertRedirect(route('faculty.dashboard', [
            'course_id' => $this->course->course_id,
            'date' => '2025-08-13',
            'tab' => 'meeting',
        ]));
        $this->assertDatabaseHas('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2025-08-11 00:00:00',
            'status' => 'present',
        ]);
        $this->assertDatabaseHas('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2025-08-13 00:00:00',
            'status' => 'absent',
        ]);
    }

    public function test_bulk_attendance_import_does_not_save_valid_files_when_another_file_is_invalid(): void
    {
        $validFile = UploadedFile::fake()->createWithContent(
            'valid-attendance.csv',
            "student_number,2025-08-11\n{$this->student->student_number},P\n",
        );
        $invalidFile = UploadedFile::fake()->createWithContent('invalid-attendance.csv', "wrong,headers\n");

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.import'), [
                'course_id' => $this->course->course_id,
                'files' => [$validFile, $invalidFile],
            ]);

        $response->assertRedirect()->assertSessionHasErrors('file');
        $this->assertDatabaseCount('attendance_records', 0);
    }

    public function test_attendance_bulk_import_rejects_more_than_ten_files(): void
    {
        $files = [];
        for ($fileNumber = 1; $fileNumber <= 11; $fileNumber++) {
            $files[] = UploadedFile::fake()->createWithContent(
                "attendance-{$fileNumber}.csv",
                "student_number,2025-08-11\n{$this->student->student_number},P\n",
            );
        }

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.import'), [
                'course_id' => $this->course->course_id,
                'files' => $files,
            ]);

        $response->assertRedirect()->assertSessionHasErrors('files');
        $this->assertDatabaseCount('attendance_records', 0);
    }

    public function test_bulk_attendance_import_rejects_mixed_layouts_for_the_same_meeting_date(): void
    {
        $dateColumnFile = UploadedFile::fake()->createWithContent(
            'date-columns.csv',
            "student_number,2025-08-11\n{$this->student->student_number},P\n",
        );
        $rowBasedFile = UploadedFile::fake()->createWithContent(
            'meeting-rows.csv',
            "meeting_date,student_number,status\n2025-08-11,{$this->student->student_number},A\n",
        );

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.import'), [
                'course_id' => $this->course->course_id,
                'files' => [$dateColumnFile, $rowBasedFile],
            ]);

        $response->assertRedirect()
            ->assertSessionHasErrors([
                'file' => 'Date 2025-08-11 mixes row-based and date-column attendance files. Use one layout for each meeting date.',
            ]);
        $this->assertDatabaseCount('attendance_records', 0);
    }

    public function test_downloaded_sample_excel_imports_date_columns_and_full_word_statuses(): void
    {
        $this->student->update(['student_number' => '20260001']);
        CourseSchedule::create([
            'course_id' => $this->course->course_id,
            'day_of_week' => 'Fri',
            'start_time' => '08:30:00',
            'end_time' => '10:00:00',
            'room' => 'F-401',
        ]);

        foreach (['20260002', '20260003', '20260004'] as $index => $studentNumber) {
            $studentUser = User::factory()->create([
                'name' => 'Sample Student '.($index + 2),
                'email' => 'sample-student-'.($index + 2).'@s.ubaguio.edu',
                'role' => 'student',
            ]);
            $student = Student::create([
                'user_id' => $studentUser->user_id,
                'student_number' => $studentNumber,
                'last_name' => 'Sample',
                'first_name' => 'Student '.($index + 2),
                'department' => 'School of Information Technology',
                'year_level' => 1,
                'program' => 'BSCS',
            ]);
            Enrollment::create([
                'student_id' => $student->student_id,
                'course_id' => $this->course->course_id,
                'status' => 'enrolled',
                'cycle_number' => 1,
            ]);
        }

        $sampleWorkbook = new UploadedFile(
            public_path('attendance-import-template.xlsx'),
            'attendance-import-template.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            UPLOAD_ERR_OK,
            true,
        );

        $response = $this->actingAs($this->facultyUser)->post(route('faculty.attendance.import'), [
            'course_id' => $this->course->course_id,
            'file' => $sampleWorkbook,
        ]);

        $response->assertRedirect(route('faculty.dashboard', [
            'course_id' => $this->course->course_id,
            'date' => '2025-10-17',
            'tab' => 'meeting',
        ]));
        $this->assertDatabaseCount('attendance_records', 12);
        $this->assertDatabaseHas('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2025-10-13 00:00:00',
            'status' => 'present',
        ]);
        $this->assertDatabaseHas('attendance_records', [
            'session_date' => '2025-10-15 00:00:00',
            'status' => 'absent',
        ]);
        $this->assertDatabaseHas('attendance_records', [
            'session_date' => '2025-10-17 00:00:00',
            'status' => 'excused',
        ]);
        $this->assertDatabaseHas('attendance_records', [
            'session_date' => '2025-10-13 00:00:00',
            'status' => 'late',
        ]);
    }

    public function test_attendance_import_uses_the_date_in_each_row_to_choose_its_schedule(): void
    {
        $schedule = $this->course->schedules()->where('day_of_week', 'Mon')->firstOrFail();
        $csv = "meeting_date,student_number,status\n2025-08-11,{$this->student->student_number},P\n";

        $response = $this->actingAs($this->facultyUser)->post(route('faculty.attendance.import'), [
            'course_id' => $this->course->course_id,
            'file' => UploadedFile::fake()->createWithContent('attendance.csv', $csv),
        ]);

        $response->assertRedirect(route('faculty.dashboard', [
            'course_id' => $this->course->course_id,
            'date' => '2025-08-11',
            'tab' => 'meeting',
        ]));
        $this->assertDatabaseHas('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'schedule_id' => $schedule->schedule_id,
            'session_date' => '2025-08-11 00:00:00',
            'status' => 'present',
        ]);
    }

    public function test_attendance_import_rejects_unscheduled_dates_without_saving_records(): void
    {
        $csv = "meeting_date,student_number,status\n2025-08-15,{$this->student->student_number},P\n";

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.import'), [
                'course_id' => $this->course->course_id,
                'file' => UploadedFile::fake()->createWithContent('attendance.csv', $csv),
            ]);

        $response->assertRedirect()
            ->assertSessionHasErrors([
                'file' => 'Attendance can only be recorded on scheduled class dates.',
            ]);
        $this->assertDatabaseMissing('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2025-08-15',
        ]);
    }

    public function test_attendance_import_maps_repeated_date_columns_to_ordered_schedule_slots(): void
    {
        $secondSchedule = CourseSchedule::create([
            'course_id' => $this->course->course_id,
            'day_of_week' => 'Mon',
            'start_time' => '10:30:00',
            'end_time' => '12:00:00',
            'room' => 'F-402',
        ]);
        $firstSchedule = $this->course->schedules()->where('day_of_week', 'Mon')->orderBy('start_time')->firstOrFail();
        $csv = "student_number,2025-08-11,2025-08-11\n{$this->student->student_number},P,A\n";

        $response = $this->actingAs($this->facultyUser)
            ->post(route('faculty.attendance.import'), [
                'course_id' => $this->course->course_id,
                'file' => UploadedFile::fake()->createWithContent('attendance.csv', $csv),
            ]);

        $response->assertRedirect(route('faculty.dashboard', [
            'course_id' => $this->course->course_id,
            'date' => '2025-08-11',
            'tab' => 'meeting',
        ]));
        $this->assertDatabaseHas('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'schedule_id' => $firstSchedule->schedule_id,
            'status' => 'present',
        ]);
        $this->assertDatabaseHas('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'schedule_id' => $secondSchedule->schedule_id,
            'status' => 'absent',
        ]);
    }

    public function test_csv_attendance_import_rejects_students_outside_the_course_without_saving(): void
    {
        $csv = "meeting_date,student_number,status\n2025-08-11,9999-9999,P\n";

        $response = $this->actingAs($this->facultyUser)
            ->from(route('faculty.dashboard', ['course_id' => $this->course->course_id]))
            ->followingRedirects()
            ->post(route('faculty.attendance.import'), [
                'course_id' => $this->course->course_id,
                'session_date' => '2025-08-11',
                'file' => UploadedFile::fake()->createWithContent('attendance.csv', $csv),
            ]);

        $response->assertSee('importHasErrors: true', false)
            ->assertSee('Upload and save attendance');
        $this->assertDatabaseCount('attendance_records', 0);
        $response->assertSee('Student 9999-9999 on row 2 is not enrolled in this course.');
    }

    public function test_attendance_import_requires_explicit_meeting_dates_in_the_file(): void
    {
        $csv = "student_number,status\n2025-0001,P\n";

        $response = $this->actingAs($this->facultyUser)
            ->from(route('faculty.dashboard', ['course_id' => $this->course->course_id]))
            ->post(route('faculty.attendance.import'), [
                'course_id' => $this->course->course_id,
                'file' => UploadedFile::fake()->createWithContent('attendance.csv', $csv),
            ]);

        $response->assertRedirect(route('faculty.dashboard', ['course_id' => $this->course->course_id]));
        $response->assertSessionHasErrors('file');
        $this->assertDatabaseCount('attendance_records', 0);
    }

    public function test_attendance_import_reports_the_php_upload_error(): void
    {
        $temporaryFile = tempnam(sys_get_temp_dir(), 'failed-attendance-upload-');
        file_put_contents($temporaryFile, 'incomplete upload');
        $failedUpload = new UploadedFile(
            $temporaryFile,
            'attendance.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            UPLOAD_ERR_INI_SIZE,
            true,
        );

        try {
            $response = $this->actingAs($this->facultyUser)
                ->from(route('faculty.dashboard', ['course_id' => $this->course->course_id]))
                ->post(route('faculty.attendance.import'), [
                    'course_id' => $this->course->course_id,
                    'session_date' => '2025-08-11',
                    'file' => $failedUpload,
                ]);

            $response->assertSessionHasErrors([
                'file' => 'The file exceeds the server upload limit. Choose a smaller file or increase upload_max_filesize and restart PHP.',
            ]);
            $this->assertDatabaseCount('attendance_records', 0);
        } finally {
            if (file_exists($temporaryFile)) {
                unlink($temporaryFile);
            }
        }
    }

    public function test_faculty_can_import_date_columns_with_gender_section_rows(): void
    {
        $csv = "student_number,2025-10-13,2025-10-15\nMALE,,\n2025-0001,P,A\nFEMALE,,\n";

        $response = $this->actingAs($this->facultyUser)->post(route('faculty.attendance.import'), [
            'course_id' => $this->course->course_id,
            'file' => UploadedFile::fake()->createWithContent('attendance.csv', $csv),
        ]);

        $response->assertRedirect(route('faculty.dashboard', [
            'course_id' => $this->course->course_id,
            'date' => '2025-10-15',
            'tab' => 'meeting',
        ]));
        $this->assertDatabaseCount('attendance_records', 2);
        $this->assertDatabaseHas('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2025-10-13 00:00:00',
            'status' => 'present',
            'grading_period' => null,
            'schedule_id' => $this->course->schedules()->where('day_of_week', 'Mon')->value('schedule_id'),
        ]);
        $this->assertDatabaseHas('attendance_records', [
            'enrollment_id' => $this->enrollment->enrollment_id,
            'session_date' => '2025-10-15 00:00:00',
            'status' => 'absent',
            'grading_period' => null,
            'schedule_id' => $this->course->schedules()->where('day_of_week', 'Wed')->value('schedule_id'),
        ]);
    }

    private function createOsaProcessedDrop(Enrollment $enrollment, string $outcome): DroppingTransaction
    {
        $enrollment->update(['status' => 'dropped']);
        $drop = DroppingTransaction::create([
            'enrollment_id' => $enrollment->enrollment_id,
            'dropped_by' => $this->faculty->faculty_id,
            'absence_hours_at_drop' => 2,
            'sequence_in_cycle' => $enrollment->droppingTransactions()->count() + 1,
            'drop_date' => '2026-10-01',
        ]);

        ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'attempt_number' => 1,
            'reason_code' => 'other',
            'reason_details' => 'OSA processing attendance access test.',
            'status' => in_array($outcome, [
                ReadmissionRequest::OUTCOME_APPROVED,
                ReadmissionRequest::OUTCOME_EXCUSED,
            ], true) ? 'approved' : 'rejected',
            'outcome' => $outcome,
            'processed_date' => '2026-10-02',
        ]);

        return $drop;
    }

    private function studentRowHtml(string $html, string $studentNumber): string
    {
        $pattern = '/<tr\b(?=[^>]*data-student-number="'.preg_quote($studentNumber, '/').'")[^>]*>.*?<\/tr>/s';
        $matchedRows = preg_match($pattern, $html, $matches);

        $this->assertSame(1, $matchedRows);
        $this->assertArrayHasKey(0, $matches);

        return $matches[0];
    }

    private function createDroppedEnrollmentWithHistory(
        string $firstName,
        string $lastName,
        string $studentNumber,
        int $dropCount,
        array $outcomes = [],
    ): Enrollment {
        $studentUser = User::factory()->create([
            'name' => "{$firstName} {$lastName}",
            'email' => strtolower($studentNumber).'@s.ubaguio.edu',
            'role' => 'student',
        ]);
        $student = Student::create([
            'user_id' => $studentUser->user_id,
            'student_number' => $studentNumber,
            'last_name' => $lastName,
            'first_name' => $firstName,
            'department' => 'School of Information Technology',
            'year_level' => 1,
            'program' => 'BSCS',
        ]);
        $enrollment = Enrollment::create([
            'student_id' => $student->student_id,
            'course_id' => $this->course->course_id,
            'status' => 'dropped',
            'cycle_number' => 1,
        ]);

        for ($dropNumber = 1; $dropNumber <= $dropCount; $dropNumber++) {
            $drop = DroppingTransaction::create([
                'enrollment_id' => $enrollment->enrollment_id,
                'dropped_by' => $this->faculty->faculty_id,
                'absence_hours_at_drop' => 2,
                'sequence_in_cycle' => $dropNumber,
                'drop_date' => '2026-10-01',
            ]);
            $outcome = $outcomes[$dropNumber - 1] ?? match ($dropNumber) {
                1 => ReadmissionRequest::OUTCOME_EXCUSED,
                2 => ReadmissionRequest::OUTCOME_NOT_EXCUSED,
                default => ReadmissionRequest::OUTCOME_REJECTED,
            };
            ReadmissionRequest::create([
                'drop_id' => $drop->drop_id,
                'attempt_number' => 1,
                'reason_code' => 'other',
                'reason_details' => 'OSA outcome drop indicator test.',
                'status' => $outcome === ReadmissionRequest::OUTCOME_EXCUSED ? 'approved' : 'rejected',
                'outcome' => $outcome,
                'processed_date' => '2026-10-02',
            ]);
        }

        return $enrollment;
    }
}
