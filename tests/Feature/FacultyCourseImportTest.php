<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\FacultyMember;
use App\Models\SchoolYear;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class FacultyCourseImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_faculty_can_import_a_class_list_and_create_its_course_schedule_and_students(): void
    {
        $facultyUser = $this->createFaculty();
        $workbookPath = $this->createClassListWorkbook([
            ['20226648', 'BABAN, ELY HENDRICK MAGUIDE', 'BSIT-SD', 'First Year', '20226648@s.ubaguio.edu'],
            ['20255023', 'GUZMAN, RHUZL LEM-EW', 'BSIT-SD', 'First Year', '20255023@s.ubaguio.edu'],
        ], hoursPerWeek: null, weeksThisSemesterLabel: true);

        try {
            $response = $this->actingAs($facultyUser)
                ->followingRedirects()
                ->post(route('faculty.courses.import.store'), [
                    'files' => [new UploadedFile(
                        $workbookPath,
                        'class-list.xlsx',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        UPLOAD_ERR_OK,
                        true,
                    )],
                ]);

            $course = Course::where('subject_code', 'AGLDEV1')->firstOrFail();
            $response->assertSee('Imported AGLDEV1 with 2 students.')
                ->assertSee('AGLDEV1');

            $this->assertSame('AGILE DEVELOPMENT', $course->course_name);
            $this->assertSame('IDB1-SD', $course->section);
            $this->assertSame(5, $course->hours_per_week);
            $this->assertSame(18, $course->weeks_per_semester);
            $this->assertSame(2, $course->schedules()->count());
            $this->assertDatabaseHas('course_schedules', [
                'course_id' => $course->course_id,
                'day_of_week' => 'Mon',
                'start_time' => '14:00:00',
                'end_time' => '17:00:00',
                'room' => 'F111',
            ]);
            $this->assertDatabaseHas('course_schedules', [
                'course_id' => $course->course_id,
                'day_of_week' => 'Fri',
                'start_time' => '14:00:00',
                'end_time' => '16:00:00',
                'room' => 'VC 01',
            ]);

            $schoolYear = SchoolYear::where('year_label', '2026-2027')->where('semester', '1st Semester')->firstOrFail();
            $this->assertSame('2026-08-10', $schoolYear->start_date->toDateString());
            $this->assertSame('2026-12-18', $schoolYear->end_date->toDateString());
            $this->assertSame(2, Student::count());
            $this->assertSame(2, Enrollment::where('course_id', $course->course_id)->count());

            $student = Student::where('student_number', '20226648')->firstOrFail();
            $this->assertSame('ELY HENDRICK MAGUIDE', $student->first_name);
            $this->assertSame('BABAN', $student->last_name);
            $this->assertSame('BSIT-SD', $student->program);
            $this->assertSame(1, $student->year_level);
            $this->assertSame('School of Information Technology', $student->department);
            $this->assertSame('student', $student->user->role);
            $this->assertNull($student->user->password);
        } finally {
            if (file_exists($workbookPath)) {
                unlink($workbookPath);
            }
        }
    }

    public function test_import_reads_numeric_student_ids_and_rosters_split_into_male_and_female_sections(): void
    {
        $facultyUser = $this->createFaculty();
        $workbookPath = $this->createClassListWorkbook(
            [
                ['20226648.0', 'BABAN, ELY HENDRICK MAGUIDE', 'BSIT-SD', 'First Year', '20226648@s.ubaguio.edu'],
                ['20255023.0', 'GUZMAN, RHUZL LEM-EW', 'BSIT-SD', 'First Year', '20255023@s.ubaguio.edu'],
                ['20254632.0', 'HINNONG, DWAYNE BITTA-O', 'BSIT-SD', 'First Year', '20254632@s.ubaguio.edu'],
                ['20254754.0', 'INIDAL, SAMEM MARANGIT', 'BSIT-SD', 'First Year', '20254754@s.ubaguio.edu'],
                ['20162422.0', 'IWASAKI, DAICHI PAWAY', 'BSIT-SD', 'First Year', '20162422@s.ubaguio.edu'],
                ['20122613.0', 'OPPOD, JAN GWYNN HULEIDEN FANGONILO', 'BSIT-SD', 'First Year', '20122613@s.ubaguio.edu'],
                ['20151744.0', 'SITO, TERENCE LEGASPI', 'BSIT-SD', 'First Year', '20151744@s.ubaguio.edu'],
            ],
            femaleStudents: [
                ['20162499.0', 'SIBLAG, EDZEL ANNE LACAMEN', 'BSIT-SD', 'First Year', '20162499@s.ubaguio.edu'],
            ],
            numericStudentNumbers: true,
        );

        try {
            $this->actingAs($facultyUser)
                ->post(route('faculty.courses.import.store'), [
                    'files' => [new UploadedFile(
                        $workbookPath,
                        'class-list.xlsx',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        UPLOAD_ERR_OK,
                        true,
                    )],
                ])
                ->assertRedirect(route('faculty.subjects'))
                ->assertSessionHas('success', 'Imported AGLDEV1 with 8 students.');

            $this->assertDatabaseHas('students', [
                'student_number' => '20226648',
                'first_name' => 'ELY HENDRICK MAGUIDE',
            ]);
            $this->assertDatabaseHas('students', [
                'student_number' => '20162499',
                'first_name' => 'EDZEL ANNE LACAMEN',
            ]);
            $this->assertDatabaseCount('enrollments', 8);
        } finally {
            if (file_exists($workbookPath)) {
                unlink($workbookPath);
            }
        }
    }

    public function test_import_uses_weeks_per_semester_from_the_class_list_header(): void
    {
        $facultyUser = $this->createFaculty();
        $workbookPath = $this->createClassListWorkbook([
            ['20226648', 'BABAN, ELY HENDRICK MAGUIDE', 'BSIT-SD', 'First Year', '20226648@s.ubaguio.edu'],
        ], weeksPerSemester: 20);

        try {
            $this->actingAs($facultyUser)
                ->post(route('faculty.courses.import.store'), [
                    'files' => [new UploadedFile(
                        $workbookPath,
                        'class-list.xlsx',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        UPLOAD_ERR_OK,
                        true,
                    )],
                ])
                ->assertRedirect(route('faculty.subjects'))
                ->assertSessionHas('success', 'Imported AGLDEV1 with 1 student.');

            $this->assertSame(20, Course::where('subject_code', 'AGLDEV1')->firstOrFail()->weeks_per_semester);
        } finally {
            if (file_exists($workbookPath)) {
                unlink($workbookPath);
            }
        }
    }

    public function test_import_uses_schedule_hours_when_header_hours_disagree(): void
    {
        $facultyUser = $this->createFaculty();
        $workbookPath = $this->createClassListWorkbook([
            ['20226648', 'BABAN, ELY HENDRICK MAGUIDE', 'BSIT-SD', 'First Year', '20226648@s.ubaguio.edu'],
        ], hoursPerWeek: 6, weeksThisSemesterLabel: true);

        try {
            $this->actingAs($facultyUser)
                ->post(route('faculty.courses.import.store'), [
                    'files' => [new UploadedFile(
                        $workbookPath,
                        'class-list.xlsx',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        UPLOAD_ERR_OK,
                        true,
                    )],
                ])
                ->assertRedirect(route('faculty.subjects'))
                ->assertSessionHas('success', 'Imported AGLDEV1 with 1 student.');

            $course = Course::where('subject_code', 'AGLDEV1')->firstOrFail();
            $this->assertSame(5, $course->hours_per_week);
            $this->assertSame(18, $course->weeks_per_semester);
        } finally {
            if (file_exists($workbookPath)) {
                unlink($workbookPath);
            }
        }
    }

    public function test_import_rejects_a_semester_total_that_conflicts_with_hours_and_weeks(): void
    {
        $facultyUser = $this->createFaculty();
        $workbookPath = $this->createClassListWorkbook([
            ['20226648', 'BABAN, ELY HENDRICK MAGUIDE', 'BSIT-SD', 'First Year', '20226648@s.ubaguio.edu'],
        ], weeksPerSemester: 20, totalSemesterHours: 95);

        try {
            $this->actingAs($facultyUser)
                ->from(route('faculty.courses.import'))
                ->post(route('faculty.courses.import.store'), [
                    'files' => [new UploadedFile(
                        $workbookPath,
                        'class-list.xlsx',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        UPLOAD_ERR_OK,
                        true,
                    )],
                ])
                ->assertRedirect(route('faculty.courses.import'))
                ->assertSessionHasErrors('files.0');

            $this->assertDatabaseCount('courses', 0);
        } finally {
            if (file_exists($workbookPath)) {
                unlink($workbookPath);
            }
        }
    }

    public function test_import_fills_missing_details_for_existing_students_and_can_repair_an_already_imported_roster(): void
    {
        $facultyUser = $this->createFaculty();
        $studentUser = User::factory()->create([
            'name' => 'DWAYNE HINNONG',
            'email' => '20254632@s.ubaguio.edu',
        ]);
        $student = Student::create([
            'user_id' => $studentUser->user_id,
            'student_number' => '20254632',
            'first_name' => 'DWAYNE',
            'last_name' => 'HINNONG',
        ]);
        $workbookPath = $this->createClassListWorkbook([
            ['20254632', 'HINNONG, DWAYNE', 'BSIT-NC', 'Second Year', '20254632@s.ubaguio.edu'],
        ], legacyHeader: true);

        try {
            $this->actingAs($facultyUser)
                ->post(route('faculty.courses.import.store'), [
                    'files' => [new UploadedFile(
                        $workbookPath,
                        'class-list.xlsx',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        UPLOAD_ERR_OK,
                        true,
                    )],
                ])
                ->assertRedirect(route('faculty.subjects'))
                ->assertSessionHas('success', 'Imported AGLDEV1 with 1 student.');

            $this->assertDatabaseHas('students', [
                'student_id' => $student->student_id,
                'department' => 'School of Information Technology',
                'year_level' => 2,
                'program' => 'BSIT-NC',
            ]);
            $this->assertDatabaseCount('courses', 1);
            $this->assertDatabaseCount('enrollments', 1);

            $student->update([
                'department' => null,
                'year_level' => null,
                'program' => null,
            ]);

            $this->actingAs($facultyUser)
                ->post(route('faculty.courses.import.store'), [
                    'files' => [new UploadedFile(
                        $workbookPath,
                        'class-list.xlsx',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        UPLOAD_ERR_OK,
                        true,
                    )],
                ])
                ->assertRedirect(route('faculty.subjects'))
                ->assertSessionHas('success', 'Roster already imported; filled missing academic details for 1 student.');

            $this->assertDatabaseHas('students', [
                'student_id' => $student->student_id,
                'department' => 'School of Information Technology',
                'year_level' => 2,
                'program' => 'BSIT-NC',
            ]);
            $this->assertDatabaseCount('courses', 1);
            $this->assertDatabaseCount('enrollments', 1);
        } finally {
            if (file_exists($workbookPath)) {
                unlink($workbookPath);
            }
        }
    }

    public function test_class_list_import_does_not_create_records_when_a_roster_email_conflicts(): void
    {
        $facultyUser = $this->createFaculty();
        $workbookPath = $this->createClassListWorkbook([
            ['20226648', 'BABAN, ELY HENDRICK MAGUIDE', 'BSIT-SD', 'First Year', $facultyUser->email],
        ]);

        try {
            $response = $this->actingAs($facultyUser)
                ->from(route('faculty.courses.import'))
                ->post(route('faculty.courses.import.store'), [
                    'files' => [new UploadedFile(
                        $workbookPath,
                        'class-list.xlsx',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        UPLOAD_ERR_OK,
                        true,
                    )],
                ]);

            $response->assertRedirect(route('faculty.courses.import'));
            $response->assertSessionHasErrors('files.0');
            $this->assertDatabaseMissing('courses', ['subject_code' => 'AGLDEV1']);
            $this->assertDatabaseCount('students', 0);
            $this->assertDatabaseCount('school_years', 0);
        } finally {
            if (file_exists($workbookPath)) {
                unlink($workbookPath);
            }
        }
    }

    public function test_faculty_can_view_the_class_list_import_form(): void
    {
        $facultyUser = $this->createFaculty();

        $response = $this->actingAs($facultyUser)->get(route('faculty.courses.import'));

        $response->assertSee('Import class list')
            ->assertSee('University Google account')
            ->assertDontSee('passwords')
            ->assertSee('Preview')
            ->assertSee('Remove')
            ->assertSee('classListFilePicker', false);
    }

    public function test_faculty_can_preview_a_selected_workbook_without_importing_it(): void
    {
        $facultyUser = $this->createFaculty();
        $workbookPath = $this->createClassListWorkbook([
            ['20226648', 'BABAN, ELY HENDRICK MAGUIDE', 'BSIT-SD', 'First Year', '20226648@s.ubaguio.edu'],
        ]);

        try {
            $this->actingAs($facultyUser)
                ->post(route('faculty.courses.import.preview'), [
                    'file' => new UploadedFile(
                        $workbookPath,
                        'class-list.xlsx',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        UPLOAD_ERR_OK,
                        true,
                    ),
                ], ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonPath('rows.0.number', 1)
                ->assertJsonPath('rows.0.cells.1', 'SUBJECT CLASS LIST')
                ->assertJsonPath('rows.9.cells.3', 'STUDENT NAME');

            $this->assertDatabaseCount('courses', 0);
            $this->assertDatabaseCount('students', 0);
        } finally {
            if (file_exists($workbookPath)) {
                unlink($workbookPath);
            }
        }
    }

    public function test_faculty_can_open_the_class_list_import_modal_from_subjects(): void
    {
        $facultyUser = $this->createFaculty();

        $response = $this->actingAs($facultyUser)->get(route('faculty.subjects'));

        $response->assertSee('Import class list')
            ->assertSee('University Google account')
            ->assertDontSee('passwords')
            ->assertSee('@click="$dispatch(\'open-class-list-import\')"', false)
            ->assertSee('@open-class-list-import.window="showClassListImport = true"', false)
            ->assertSee('x-data="{ showClassListImport: false }"', false)
            ->assertSee(route('faculty.courses.import.store'))
            ->assertSee('class-list-file')
            ->assertSee('name="files[]"', false)
            ->assertSee('multiple', false)
            ->assertSee('Preview')
            ->assertSee('Remove')
            ->assertSee('classListFilePicker', false);
    }

    public function test_faculty_can_import_multiple_class_lists_and_successful_files_are_kept_when_one_fails(): void
    {
        $facultyUser = $this->createFaculty();
        $firstWorkbookPath = $this->createClassListWorkbook([
            ['20226648', 'BABAN, ELY HENDRICK MAGUIDE', 'BSIT-SD', 'First Year', '20226648@s.ubaguio.edu'],
        ]);
        $secondWorkbookPath = $this->createClassListWorkbook([
            ['20255023', 'GUZMAN, RHUZL LEM-EW', 'BSIT-SD', 'First Year', '20255023@s.ubaguio.edu'],
        ], 'NET101', 'NETWORKING', 'NET1-SD', 'Schedule: M 2:00 PM-5:00 PM (F112), F 2:00 PM-4:00 PM (VC 02)');
        $conflictingWorkbookPath = $this->createClassListWorkbook([
            ['20255024', 'SAMPLE, STUDENT', 'BSIT-SD', 'First Year', $facultyUser->email],
        ], 'MATH201', 'MATHEMATICS', 'MATH1-SD', 'Schedule: M 2:00 PM-5:00 PM (F113), F 2:00 PM-4:00 PM (VC 03)');

        try {
            $response = $this->actingAs($facultyUser)
                ->followingRedirects()
                ->post(route('faculty.courses.import.store'), [
                    'files' => [
                        new UploadedFile(
                            $firstWorkbookPath,
                            'class-list-one.xlsx',
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            UPLOAD_ERR_OK,
                            true,
                        ),
                        new UploadedFile(
                            $secondWorkbookPath,
                            'class-list-two.xlsx',
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            UPLOAD_ERR_OK,
                            true,
                        ),
                        new UploadedFile(
                            $conflictingWorkbookPath,
                            'class-list-conflict.xlsx',
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            UPLOAD_ERR_OK,
                            true,
                        ),
                    ],
                ]);

            $response->assertSee('Imported AGLDEV1 with 1 student.')
                ->assertSee('Imported NET101 with 1 student.')
                ->assertSee('class-list-conflict.xlsx: The email '.$facultyUser->email);

            $this->assertDatabaseCount('courses', 2);
            $this->assertDatabaseCount('students', 2);
            $this->assertDatabaseMissing('courses', ['subject_code' => 'MATH201']);
        } finally {
            foreach ([$firstWorkbookPath, $secondWorkbookPath, $conflictingWorkbookPath] as $workbookPath) {
                if (file_exists($workbookPath)) {
                    unlink($workbookPath);
                }
            }
        }
    }

    public function test_class_list_import_error_reopens_the_modal_on_subjects_page(): void
    {
        $facultyUser = $this->createFaculty();
        $workbookPath = $this->createClassListWorkbook([
            ['20226648', 'BABAN, ELY HENDRICK MAGUIDE', 'BSIT-SD', 'First Year', $facultyUser->email],
        ]);

        try {
            $this->actingAs($facultyUser)
                ->from(route('faculty.subjects'))
                ->followingRedirects()
                ->post(route('faculty.courses.import.store'), [
                    'files' => [new UploadedFile(
                        $workbookPath,
                        'class-list.xlsx',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        UPLOAD_ERR_OK,
                        true,
                    )],
                ])
                ->assertSee('showClassListImport: true', false)
                ->assertSee('class-list-file')
                ->assertSee('The class list could not be imported:');
        } finally {
            if (file_exists($workbookPath)) {
                unlink($workbookPath);
            }
        }
    }

    public function test_class_list_import_reports_the_php_upload_error(): void
    {
        $facultyUser = $this->createFaculty();
        $temporaryFile = tempnam(sys_get_temp_dir(), 'failed-class-list-upload-');
        file_put_contents($temporaryFile, 'incomplete upload');
        $failedUpload = new UploadedFile(
            $temporaryFile,
            'class-list.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            UPLOAD_ERR_INI_SIZE,
            true,
        );

        try {
            $response = $this->actingAs($facultyUser)
                ->from(route('faculty.courses.import'))
                ->post(route('faculty.courses.import.store'), [
                    'files' => [$failedUpload],
                ]);

            $response->assertSessionHasErrors([
                'files.0' => 'class-list.xlsx: The file exceeds the server upload limit. Choose a smaller file or increase upload_max_filesize and restart PHP.',
            ]);
            $this->assertDatabaseCount('courses', 0);
        } finally {
            if (file_exists($temporaryFile)) {
                unlink($temporaryFile);
            }
        }
    }

    private function createFaculty(): User
    {
        $facultyUser = User::factory()->faculty()->create();

        FacultyMember::create([
            'user_id' => $facultyUser->user_id,
            'full_name' => $facultyUser->name,
            'department' => 'School of Information Technology',
            'suppress_schedule_warnings' => false,
        ]);

        return $facultyUser;
    }

    /**
     * @param  array<int, array{0: string, 1: string, 2: string, 3: string, 4: string}>  $students
     */
    private function createClassListWorkbook(
        array $students,
        string $subjectCode = 'AGLDEV1',
        string $courseName = 'AGILE DEVELOPMENT',
        string $section = 'IDB1-SD',
        string $schedule = 'Schedule: M 2:00 PM-5:00 PM (F111), F 2:00 PM-4:00 PM (VC 01)',
        int $weeksPerSemester = 18,
        ?int $hoursPerWeek = 5,
        bool $legacyHeader = false,
        ?int $totalSemesterHours = null,
        array $femaleStudents = [],
        bool $numericStudentNumbers = false,
        bool $weeksThisSemesterLabel = false,
    ): string {
        $path = tempnam(sys_get_temp_dir(), 'class-list-');
        $archive = new \ZipArchive;
        $archive->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $archive->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $archive->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $archive->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="ClassList" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $archive->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');

        if ($legacyHeader) {
            $rows = [
                '<row r="5">'.$this->inlineCell('B5', 'SUBJECT CLASS LISTSCHOOL OF INFORMATION TECHNOLOGYFirst Semester, 2026 - 2027Section : 2 - '.$section.'Subject: '.$subjectCode.' ('.$courseName.')'.$schedule.'Total:'.count($students)).'</row>',
                '<row r="6">'.$this->inlineCell('B6', 'MALES').$this->inlineCell('D6', 'STUDENT NAME').$this->inlineCell('G6', 'COURSE/PROGRAM').$this->inlineCell('J6', 'LEVEL').$this->inlineCell('K6', 'EMAIL ADDRESS').'</row>',
            ];
            $firstStudentRow = 7;
        } else {
            $hoursLabel = $hoursPerWeek === null ? '' : 'Hours/Week: '.$hoursPerWeek.' (Mon: 3 hrs, Fri: 2 hrs)';
            $weeksLabel = $weeksThisSemesterLabel
                ? 'Weeks this semester: '.$weeksPerSemester
                : 'Weeks/Sem: '.$weeksPerSemester.' (Total: '.($totalSemesterHours ?? ($hoursPerWeek * $weeksPerSemester)).' hrs)';
            $rows = [
                '<row r="1">'.$this->inlineCell('B1', 'SUBJECT CLASS LIST').'</row>',
                '<row r="2">'.$this->inlineCell('B2', 'SCHOOL OF INFORMATION TECHNOLOGY').'</row>',
                '<row r="3">'.$this->inlineCell('B3', 'First Semester, 2026 - 2027').'</row>',
                '<row r="4">'.$this->inlineCell('B4', 'Section : 2 - '.$section).'</row>',
                '<row r="5">'.$this->inlineCell('B5', 'Subject: '.$subjectCode.' ('.$courseName.')').'</row>',
                '<row r="6">'.$this->inlineCell('B6', $schedule).'</row>',
                '<row r="7">'.$this->inlineCell('B7', $hoursLabel).'</row>',
                '<row r="8">'.$this->inlineCell('B8', $weeksLabel).'</row>',
                '<row r="9">'.$this->inlineCell('B9', 'Total: '.count($students).' (Male: 1 | Female: 1)').'</row>',
                '<row r="10">'.$this->inlineCell('B10', 'MALES').$this->inlineCell('D10', 'STUDENT NAME').$this->inlineCell('G10', 'COURSE/PROGRAM').$this->inlineCell('J10', 'LEVEL').$this->inlineCell('K10', 'EMAIL ADDRESS').'</row>',
            ];
            $firstStudentRow = 11;
        }

        $appendStudents = function (array $studentRows, int $firstRow) use (&$rows, $numericStudentNumbers): void {
            foreach ($studentRows as $index => $student) {
                $rowNumber = $index + $firstRow;
                $studentNumberCell = $numericStudentNumbers
                    ? '<c r="C'.$rowNumber.'"><v>'.$student[0].'</v></c>'
                    : $this->inlineCell('C'.$rowNumber, $student[0]);
                $rows[] = '<row r="'.$rowNumber.'">'
                    .$studentNumberCell
                    .$this->inlineCell('D'.$rowNumber, $student[1])
                    .$this->inlineCell('G'.$rowNumber, $student[2])
                    .$this->inlineCell('J'.$rowNumber, $student[3])
                    .$this->inlineCell('K'.$rowNumber, $student[4])
                    .'</row>';
            }
        };
        $appendStudents($students, $firstStudentRow);

        if ($femaleStudents !== []) {
            $femaleHeaderRow = $firstStudentRow + count($students);
            $rows[] = '<row r="'.$femaleHeaderRow.'">'
                .$this->inlineCell('B'.$femaleHeaderRow, 'FEMALES')
                .$this->inlineCell('D'.$femaleHeaderRow, 'STUDENT NAME')
                .$this->inlineCell('G'.$femaleHeaderRow, 'COURSE/PROGRAM')
                .$this->inlineCell('J'.$femaleHeaderRow, 'LEVEL')
                .$this->inlineCell('K'.$femaleHeaderRow, 'EMAIL ADDRESS')
                .'</row>';
            $appendStudents($femaleStudents, $femaleHeaderRow + 1);
        }

        $archive->addFromString(
            'xl/worksheets/sheet1.xml',
            '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.implode('', $rows).'</sheetData></worksheet>',
        );
        $archive->close();

        return $path;
    }

    private function inlineCell(string $cell, string $value): string
    {
        return '<c r="'.$cell.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
    }
}
