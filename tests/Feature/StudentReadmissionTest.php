<?php

namespace Tests\Feature;

use App\Mail\ReadmissionDecisionMail;
use App\Models\AttendanceRecord;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\DroppingTransaction;
use App\Models\Enrollment;
use App\Models\FacultyMember;
use App\Models\Guardian;
use App\Models\ReadmissionRequest;
use App\Models\SchoolYear;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile as SymfonyUploadedFile;
use Tests\TestCase;

class StudentReadmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_readmission_requests_do_not_store_a_submission_channel(): void
    {
        $this->assertSame(false, Schema::hasColumn('readmission_requests', 'channel'));
    }

    public function test_dropped_student_can_view_all_recorded_absences_in_date_order(): void
    {
        [$user, $student, $faculty, $enrollment] = $this->createDroppedStudent();
        $this->createAbsence($enrollment, $faculty, '2026-10-05', 'first_grading');
        $this->createAbsence($enrollment, $faculty, '2026-10-07', 'midterms');
        $this->createAbsence($enrollment, $faculty, '2026-10-09', null);

        $response = $this->actingAs($user)
            ->get(route('student.readmissions.create', $enrollment));

        $response->assertOk();
        $response->assertSee($student->student_number);
        $response->assertSee($student->first_name);
        $response->assertSee($student->last_name);
        $response->assertSee('Year level')
            ->assertSee('2')
            ->assertSee('School / college')
            ->assertSee('School of Information Technology')
            ->assertSee('BSIT');
        $response->assertSee('Introduction to Computing');
        $response->assertSee('CS1A');
        $response->assertSee('Times dropped from this class');
        $response->assertSee('Professor Example');
        $response->assertSee('Parent Example');
        $response->assertSee('guardian@example.test');
        $response->assertSee('shown together in date order');
        $response->assertSee('Submit legitimate supporting documents only');
        $response->assertSee('Oct 5, 2026');
        $response->assertSee('Oct 7, 2026');
        $response->assertSee('Oct 9, 2026');
    }

    public function test_student_dashboard_displays_readmission_action_for_dropped_class(): void
    {
        [$user, , , $enrollment, $drop] = $this->createDroppedStudent();
        $drop->update(['drop_type' => DroppingTransaction::TYPE_PERMANENT]);

        $response = $this->actingAs($user)->get(route('student.dashboard'));

        $response->assertSee('Request readmission');
        $response->assertSee('Permanent-drop case · OSA may review readmission');
        $response->assertSee(route('student.readmissions.create', $enrollment));
    }

    public function test_student_with_multiple_drops_sees_osa_guidance_and_can_still_submit_readmission(): void
    {
        [$user, , $faculty, $enrollment] = $this->createDroppedStudent();
        DroppingTransaction::create([
            'enrollment_id' => $enrollment->enrollment_id,
            'dropped_by' => $faculty->faculty_id,
            'absence_hours_at_drop' => 6,
            'sequence_in_cycle' => 2,
            'drop_date' => '2026-10-10',
        ]);

        $this->actingAs($user)
            ->get(route('student.readmissions.create', $enrollment))
            ->assertSee('Please visit the OSA site')
            ->assertSee('This is drop number 2 from this class.')
            ->assertSee('Continue to readmission request')
            ->assertSee(route('student.readmissions.store', $enrollment), false);

        $this->post(route('student.readmissions.store', $enrollment), [
            'reason_code' => 'tardiness_time',
        ])
            ->assertRedirect(route('student.dashboard'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('readmission_requests', [
            'drop_id' => $enrollment->droppingTransactions()->latest('drop_id')->firstOrFail()->drop_id,
            'status' => 'pending',
        ]);
    }

    public function test_student_dashboard_shows_drop_reasons_history_and_readmission_outcomes(): void
    {
        [$user, , $faculty, $enrollment, $firstDrop] = $this->createDroppedStudent();
        $firstDrop->update([
            'drop_type' => DroppingTransaction::TYPE_INSTRUCTOR_REFERRAL,
            'instructor_reason' => 'The student needs additional academic support.',
        ]);
        ReadmissionRequest::create([
            'drop_id' => $firstDrop->drop_id,
            'reason_code' => 'mental_health',
            'status' => 'rejected',
            'outcome' => ReadmissionRequest::OUTCOME_NOT_EXCUSED,
            'rejection_reason' => 'Please provide more information.',
        ]);

        $secondDrop = DroppingTransaction::create([
            'enrollment_id' => $enrollment->enrollment_id,
            'dropped_by' => $faculty->faculty_id,
            'absence_hours_at_drop' => 6,
            'sequence_in_cycle' => 2,
            'drop_date' => '2026-10-10',
            'drop_type' => DroppingTransaction::TYPE_PERMANENT,
        ]);
        ReadmissionRequest::create([
            'drop_id' => $secondDrop->drop_id,
            'reason_code' => 'dental_medical',
            'status' => 'approved',
            'outcome' => ReadmissionRequest::OUTCOME_EXCUSED,
        ]);

        $response = $this->actingAs($user)->get(route('student.dashboard'));

        $response->assertSee('Drop history');
        $response->assertSee('Total drops: 2');
        $response->assertSee('Faculty reason for drop');
        $response->assertSee('The student needs additional academic support.');
        $response->assertSee('Absence hours reached the permanent-drop threshold.');
        $response->assertSee('2 total drops');
        $response->assertSee('Please provide more information.');
        $response->assertSee('Not excused');
        $response->assertSee('Excused');
    }

    public function test_osa_review_includes_guardian_absences_and_policy_consent(): void
    {
        [, $student, $faculty, $enrollment, $drop] = $this->createDroppedStudent();
        $drop->update([
            'drop_type' => DroppingTransaction::TYPE_INSTRUCTOR_REFERRAL,
            'instructor_reason' => 'The student needs OSA support for a personal circumstance.',
        ]);
        $this->createAbsence($enrollment, $faculty, '2026-10-05', 'first_grading');
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'dental_medical',
            'policy_acknowledged_at' => '2026-10-11 10:00:00',
        ]);
        $osaUser = User::factory()->osaStaff()->create();

        $this->actingAs($osaUser)
            ->get(route('osa.readmissions'))
            ->assertSee('Faculty referral')
            ->assertSee('The student needs OSA support for a personal circumstance.');

        $response = $this->actingAs($osaUser)
            ->get(route('osa.readmissions.show', $readmission->readmission_id));

        $response->assertOk();
        $response->assertSee('Dental and medical concerns');
        $response->assertSee($student->honorifics);
        $response->assertSee('Year level')
            ->assertSee('2')
            ->assertSee('School / college')
            ->assertSee('School of Information Technology')
            ->assertSee('BSIT');
        $response->assertSee('Parent Example');
        $response->assertSee('09171234567');
        $response->assertSee('Oct 5, 2026');
        $response->assertSee('Policy consent');
        $response->assertSee('Acknowledged on');
        $response->assertSee('Faculty referral to OSA');
        $response->assertSee('The student needs OSA support for a personal circumstance.');
        $response->assertSee('Excuse dates and reactivate');
        $response->assertSee('Mark as not excused');
        $response->assertDontSee('Approve and reactivate');
        $response->assertDontSee('Reject for the term');
    }

    public function test_osa_can_review_readmission_for_a_permanent_drop_case(): void
    {
        [$studentUser, , $faculty, , $drop] = $this->createDroppedStudent();
        $drop->update(['drop_type' => DroppingTransaction::TYPE_PERMANENT]);
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'mental_health',
            'policy_acknowledged_at' => '2026-10-11 10:00:00',
        ]);
        $osaUser = User::factory()->osaStaff()->create();
        $facultyUser = User::query()->findOrFail($faculty->user_id);

        $this->actingAs($osaUser)
            ->get(route('osa.readmissions'))
            ->assertSee('Permanent')
            ->assertSee('OSA may still review readmission.')
            ->assertDontSee('Channel');

        $this->actingAs($osaUser)
            ->get(route('osa.readmissions.show', $readmission->readmission_id))
            ->assertSee('Permanent-drop level (20% of semester hours)')
            ->assertSee('OSA may still review and approve readmission.')
            ->assertDontSee('Submission channel');

        Mail::fake();

        $this->actingAs($osaUser)
            ->post(route('osa.readmissions.excuse', $readmission->readmission_id), [
                'reporting_date' => '2026-10-11',
            ])
            ->assertRedirect(route('osa.readmissions'));

        Mail::assertSent(ReadmissionDecisionMail::class, [$studentUser->email, $facultyUser->email]);
        $this->assertDatabaseHas('readmission_requests', [
            'readmission_id' => $readmission->readmission_id,
            'status' => 'approved',
            'outcome' => ReadmissionRequest::OUTCOME_EXCUSED,
        ]);
        $this->assertDatabaseHas('enrollments', [
            'enrollment_id' => $drop->enrollment_id,
            'status' => 'readmitted',
        ]);
        $this->assertDatabaseHas('notifications', [
            'readmission_id' => $readmission->readmission_id,
            'notification_type' => 'readmission_excused',
        ]);

        $this->actingAs($osaUser)
            ->get(route('osa.archive.readmissions'))
            ->assertSee('Permanent')
            ->assertDontSee('Channel');
    }

    public function test_dropped_student_can_submit_a_readmission_request_with_a_pdf_supporting_document(): void
    {
        [$user, $student, , $enrollment] = $this->createDroppedStudent();
        Storage::fake('s3');
        config(['filesystems.private_disk' => 's3']);

        $response = $this->actingAs($user)
            ->post(route('student.readmissions.store', $enrollment), [
                'reason_code' => 'dental_medical',
                'reason_details' => 'I was unable to attend due to a medical concern.',
                'consent' => '1',
                'attachment' => UploadedFile::fake()->create('medical-certificate.pdf', 10, 'application/pdf'),
                'student_id' => 999999,
                'section' => 'FORGED',
            ]);

        $response->assertRedirect(route('student.dashboard'));
        $response->assertSessionHas('success');

        $readmission = ReadmissionRequest::query()->firstOrFail();
        $this->assertSame('dental_medical', $readmission->reason_code);
        $this->assertSame('I was unable to attend due to a medical concern.', $readmission->reason_details);
        $this->assertSame('pending', $readmission->status);
        $this->assertNotNull($readmission->policy_acknowledged_at);
        $this->assertSame(
            $student->student_id,
            $readmission->droppingTransaction->enrollment->student_id,
        );

        $document = $readmission->excuseDocuments()->firstOrFail();
        $this->assertSame('supporting_document', $document->document_type);
        Storage::disk('s3')->assertExists($document->file_path);

        $this->actingAs(User::factory()->osaStaff()->create())
            ->get(route('osa.readmissions'))
            ->assertSee($student->student_number)
            ->assertSee('Dental and medical concerns');
    }

    public function test_dropped_student_can_submit_a_readmission_request_with_a_docx_supporting_document(): void
    {
        [$user, , , $enrollment] = $this->createDroppedStudent();
        Storage::fake();

        $response = $this->actingAs($user)
            ->post(route('student.readmissions.store', $enrollment), [
                'reason_code' => 'dental_medical',
                'consent' => '1',
                'attachment' => UploadedFile::fake()->create(
                    'medical-certificate.docx',
                    10,
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                ),
            ]);

        $response->assertRedirect(route('student.dashboard'));
        $response->assertSessionHas('success');

        $document = ReadmissionRequest::query()->firstOrFail()->excuseDocuments()->firstOrFail();
        Storage::assertExists($document->file_path);
    }

    public function test_other_reason_requires_additional_details(): void
    {
        [$user, , , $enrollment] = $this->createDroppedStudent();

        $response = $this->actingAs($user)
            ->from(route('student.readmissions.create', $enrollment))
            ->post(route('student.readmissions.store', $enrollment), [
                'reason_code' => 'other',
                'consent' => '1',
            ]);

        $response->assertSessionHasErrors('reason_details');
        $this->assertDatabaseCount('readmission_requests', 0);
    }

    public function test_readmission_request_uses_the_login_policy_agreement_without_requiring_duplicate_consent(): void
    {
        [$user, , , $enrollment] = $this->createDroppedStudent();

        $response = $this->actingAs($user)
            ->from(route('student.readmissions.create', $enrollment))
            ->post(route('student.readmissions.store', $enrollment), [
                'reason_code' => 'mental_health',
            ]);

        $response->assertRedirect(route('student.dashboard'));
        $this->assertDatabaseCount('readmission_requests', 1);
    }

    #[DataProvider('unsupportedSupportingDocuments')]
    public function test_supporting_document_rejects_jpeg_and_png_uploads(string $fileName): void
    {
        [$user, , , $enrollment] = $this->createDroppedStudent();
        Storage::fake();

        $response = $this->actingAs($user)
            ->from(route('student.readmissions.create', $enrollment))
            ->post(route('student.readmissions.store', $enrollment), [
                'reason_code' => 'mental_health',
                'consent' => '1',
                'attachment' => UploadedFile::fake()->image($fileName),
            ]);

        $response->assertSessionHasErrors([
            'attachment' => 'The supporting document must be a PDF or DOCX file.',
        ]);
        $this->assertDatabaseCount('readmission_requests', 0);
        $this->assertSame([], Storage::allFiles('readmission-documents'));
    }

    public static function unsupportedSupportingDocuments(): array
    {
        return [
            'JPEG' => ['medical-certificate.jpg'],
            'PNG' => ['medical-certificate.png'],
        ];
    }

    public function test_dental_medical_and_personal_family_reasons_require_a_document(): void
    {
        [$user, , , $enrollment] = $this->createDroppedStudent();

        $response = $this->actingAs($user)
            ->from(route('student.readmissions.create', $enrollment))
            ->post(route('student.readmissions.store', $enrollment), [
                'reason_code' => 'dental_medical',
                'consent' => '1',
            ]);

        $response->assertSessionHasErrors([
            'attachment' => 'Please upload a PDF or DOCX supporting document for this reason.',
        ]);
        $this->assertDatabaseCount('readmission_requests', 0);
    }

    public function test_upload_size_failure_shows_a_specific_server_limit_message(): void
    {
        [$user, , , $enrollment] = $this->createDroppedStudent();
        $temporaryFile = tempnam(sys_get_temp_dir(), 'failed-upload-');
        file_put_contents($temporaryFile, 'invalid upload');
        $failedUpload = new SymfonyUploadedFile(
            $temporaryFile,
            'medical.pdf',
            'application/pdf',
            UPLOAD_ERR_INI_SIZE,
            true,
        );

        try {
            $response = $this->actingAs($user)
                ->from(route('student.readmissions.create', $enrollment))
                ->post(route('student.readmissions.store', $enrollment), [
                    'reason_code' => 'dental_medical',
                    'consent' => '1',
                    'attachment' => $failedUpload,
                ]);

            $response->assertSessionHasErrors([
                'attachment' => 'The supporting document exceeds the server upload limit. Choose a smaller PDF or DOCX file or increase upload_max_filesize and restart PHP.',
            ]);
            $this->assertDatabaseCount('readmission_requests', 0);
        } finally {
            if (file_exists($temporaryFile)) {
                unlink($temporaryFile);
            }
        }
    }

    public function test_student_cannot_request_readmission_for_another_students_dropped_enrollment(): void
    {
        [, , , $enrollment] = $this->createDroppedStudent();
        [$otherStudentUser] = $this->createDroppedStudent('F-402');

        $response = $this->actingAs($otherStudentUser)
            ->get(route('student.readmissions.create', $enrollment));

        $response->assertNotFound();
    }

    public function test_student_cannot_request_readmission_for_an_active_enrollment(): void
    {
        [$user, , , $enrollment] = $this->createDroppedStudent();
        $enrollment->update(['status' => 'enrolled']);

        $response = $this->actingAs($user)
            ->get(route('student.readmissions.create', $enrollment));

        $response->assertNotFound();
    }

    public function test_student_cannot_submit_a_second_request_for_the_same_drop(): void
    {
        [$user, , , $enrollment, $drop] = $this->createDroppedStudent();
        ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'dental_medical',
        ]);

        $response = $this->actingAs($user)
            ->post(route('student.readmissions.store', $enrollment), [
                'reason_code' => 'mental_health',
                'consent' => '1',
            ]);

        $response->assertRedirect(route('student.dashboard'));
        $response->assertSessionHas('info');
        $this->assertDatabaseCount('readmission_requests', 1);
    }

    public function test_student_cannot_resubmit_after_a_not_excused_decision(): void
    {
        [$user, , $faculty, $enrollment, $drop] = $this->createDroppedStudent();
        $facultyUser = User::query()->findOrFail($faculty->user_id);
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'attempt_number' => 1,
            'reason_code' => 'other',
            'reason_details' => 'My original explanation.',
        ]);

        Mail::fake();
        $this->actingAs(User::factory()->osaStaff()->create())
            ->post(route('osa.readmissions.not-excused', $readmission->readmission_id), [
                'rejection_reason' => 'Please submit an updated supporting document.',
            ])
            ->assertRedirect(route('osa.readmissions'));

        Mail::assertSent(ReadmissionDecisionMail::class, [$user->email, $facultyUser->email]);
        $this->assertDatabaseHas('readmission_requests', [
            'readmission_id' => $readmission->readmission_id,
            'status' => 'rejected',
            'outcome' => ReadmissionRequest::OUTCOME_NOT_EXCUSED,
        ]);

        $this->actingAs($user)
            ->get(route('student.readmissions.create', $enrollment))
            ->assertRedirect(route('student.dashboard'))
            ->assertSessionHas('info');

        $response = $this->actingAs($user)
            ->post(route('student.readmissions.store', $enrollment), [
                'reason_code' => 'other',
                'reason_details' => 'My updated explanation.',
            ]);

        $response->assertRedirect(route('student.dashboard'));
        $response->assertSessionHas('info');
        $this->assertDatabaseCount('readmission_requests', 1);
    }

    public function test_osa_excused_date_range_reactivates_enrollment_and_deducts_only_matching_absence_hours(): void
    {
        [$user, , $faculty, $enrollment, $drop] = $this->createDroppedStudent();
        $facultyUser = User::query()->findOrFail($faculty->user_id);
        $withinRange = $this->createAbsence($enrollment, $faculty, '2026-10-05', null);
        $secondMondaySchedule = CourseSchedule::create([
            'course_id' => $enrollment->course_id,
            'day_of_week' => 'Mon',
            'start_time' => '10:00:00',
            'end_time' => '12:30:00',
        ]);
        $withinRange->update(['schedule_id' => $secondMondaySchedule->schedule_id]);
        $drop->update(['absence_hours_at_drop' => 4.5]);
        $outsideRange = $this->createAbsence($enrollment, $faculty, '2026-10-07', null);
        $outsideRange->update(['hours_absent' => 3]);
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'mental_health',
        ]);
        $osaUser = User::factory()->osaStaff()->create();
        Mail::fake();
        $this->actingAs($osaUser)
            ->post(route('osa.readmissions.excuse', $readmission->readmission_id), [
                'excused_dates' => ['2026-10-05'],
            ])
            ->assertRedirect(route('osa.readmissions'))
            ->assertSessionHas('success');

        Mail::assertSent(ReadmissionDecisionMail::class, [$user->email, $facultyUser->email]);
        $this->assertDatabaseHas('readmission_requests', [
            'readmission_id' => $readmission->readmission_id,
            'status' => 'approved',
            'outcome' => ReadmissionRequest::OUTCOME_EXCUSED,
            'excused_from' => '2026-10-05',
            'excused_through' => '2026-10-05',
            'excused_dates' => '["2026-10-05"]',
            'excused_hours_deducted' => 2.5,
        ]);
        $this->assertDatabaseHas('attendance_records', [
            'attendance_id' => $withinRange->attendance_id,
            'status' => 'excused',
            'hours_absent' => null,
        ]);
        $this->assertDatabaseHas('attendance_records', [
            'attendance_id' => $outsideRange->attendance_id,
            'status' => 'absent',
            'hours_absent' => 3,
        ]);
        $this->assertDatabaseHas('enrollments', [
            'enrollment_id' => $enrollment->enrollment_id,
            'status' => 'readmitted',
        ]);
        $this->assertDatabaseHas('dropping_transactions', [
            'drop_id' => $drop->drop_id,
            'absence_hours_at_drop' => 2,
        ]);
    }

    public function test_osa_excusal_selection_excludes_absences_from_a_previous_readmission_cycle(): void
    {
        [, , $faculty, $enrollment, $firstDrop] = $this->createDroppedStudent();
        $this->createAbsence($enrollment, $faculty, '2026-10-01', null);
        $this->createAbsence($enrollment, $faculty, '2026-10-10', null);
        $firstDrop->update(['drop_date' => '2026-10-01']);

        ReadmissionRequest::create([
            'drop_id' => $firstDrop->drop_id,
            'reason_code' => 'mental_health',
            'status' => 'approved',
            'outcome' => ReadmissionRequest::OUTCOME_EXCUSED,
        ]);
        $secondDrop = DroppingTransaction::create([
            'enrollment_id' => $enrollment->enrollment_id,
            'dropped_by' => $faculty->faculty_id,
            'absence_hours_at_drop' => 3,
            'sequence_in_cycle' => 2,
            'drop_date' => '2026-10-10',
        ]);
        $secondRequest = ReadmissionRequest::create([
            'drop_id' => $secondDrop->drop_id,
            'reason_code' => 'mental_health',
        ]);

        $this->actingAs(User::factory()->osaStaff()->create())
            ->get(route('osa.readmissions.show', $secondRequest->readmission_id))
            ->assertOk()
            ->assertDontSee('value="2026-10-01"', false)
            ->assertSee('value="2026-10-10"', false);
    }

    public function test_osa_cannot_excuse_an_absence_outside_the_current_drop_cycle(): void
    {
        [, , $faculty, $enrollment, $drop] = $this->createDroppedStudent();
        $this->createAbsence($enrollment, $faculty, '2026-10-05', null);
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'mental_health',
        ]);

        $this->actingAs(User::factory()->osaStaff()->create())
            ->from(route('osa.readmissions.show', $readmission->readmission_id))
            ->post(route('osa.readmissions.excuse', $readmission->readmission_id), [
                'excused_dates' => ['2026-10-07'],
            ])
            ->assertSessionHasErrors('excused_dates');

        $this->assertDatabaseHas('readmission_requests', [
            'readmission_id' => $readmission->readmission_id,
            'status' => 'pending',
            'outcome' => null,
        ]);
        $this->assertDatabaseHas('enrollments', [
            'enrollment_id' => $drop->enrollment_id,
            'status' => 'dropped',
        ]);
    }

    public function test_osa_can_excuse_one_selected_absence_date(): void
    {
        [, , $faculty, $enrollment, $drop] = $this->createDroppedStudent();
        $absence = $this->createAbsence($enrollment, $faculty, '2026-10-05', null);
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'mental_health',
        ]);

        $this->actingAs(User::factory()->osaStaff()->create())
            ->from(route('osa.readmissions.show', $readmission->readmission_id))
            ->post(route('osa.readmissions.excuse', $readmission->readmission_id), [
                'excused_dates' => ['2026-10-05'],
            ])
            ->assertRedirect(route('osa.readmissions'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('readmission_requests', [
            'readmission_id' => $readmission->readmission_id,
            'status' => 'approved',
            'outcome' => ReadmissionRequest::OUTCOME_EXCUSED,
            'excused_from' => '2026-10-05',
            'excused_through' => '2026-10-05',
        ]);
        $this->assertDatabaseHas('attendance_records', [
            'attendance_id' => $absence->attendance_id,
            'status' => 'excused',
        ]);
    }

    public function test_osa_can_excuse_multiple_selected_absence_dates(): void
    {
        [, , $faculty, $enrollment, $drop] = $this->createDroppedStudent();
        $firstAbsence = $this->createAbsence($enrollment, $faculty, '2026-10-05', null);
        $secondAbsence = $this->createAbsence($enrollment, $faculty, '2026-10-07', null);
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'mental_health',
        ]);

        $this->actingAs(User::factory()->osaStaff()->create())
            ->from(route('osa.readmissions.show', $readmission->readmission_id))
            ->post(route('osa.readmissions.excuse', $readmission->readmission_id), [
                'excused_dates' => ['2026-10-05', '2026-10-07'],
            ])
            ->assertRedirect(route('osa.readmissions'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('readmission_requests', [
            'readmission_id' => $readmission->readmission_id,
            'status' => 'approved',
            'outcome' => ReadmissionRequest::OUTCOME_EXCUSED,
            'excused_from' => '2026-10-05',
            'excused_through' => '2026-10-07',
        ]);
        $this->assertDatabaseHas('attendance_records', [
            'attendance_id' => $firstAbsence->attendance_id,
            'status' => 'excused',
        ]);
        $this->assertDatabaseHas('attendance_records', [
            'attendance_id' => $secondAbsence->attendance_id,
            'status' => 'excused',
        ]);
    }

    public function test_osa_not_excused_reason_is_saved_and_shown_to_the_student(): void
    {
        [$user, , $faculty, $enrollment, $drop] = $this->createDroppedStudent();
        $facultyUser = User::query()->findOrFail($faculty->user_id);
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'mental_health',
        ]);
        $osaUser = User::factory()->osaStaff()->create();
        $reason = 'Please include the missing supporting information.';

        Mail::fake();
        $this->actingAs($osaUser)
            ->post(route('osa.readmissions.not-excused', $readmission->readmission_id), [
                'rejection_reason' => $reason,
            ])
            ->assertRedirect(route('osa.readmissions'));

        Mail::assertSent(ReadmissionDecisionMail::class, [$user->email, $facultyUser->email]);
        $this->assertDatabaseHas('readmission_requests', [
            'readmission_id' => $readmission->readmission_id,
            'status' => 'rejected',
            'outcome' => ReadmissionRequest::OUTCOME_NOT_EXCUSED,
            'rejection_reason' => $reason,
        ]);
        $this->assertDatabaseHas('notifications', [
            'readmission_id' => $readmission->readmission_id,
            'notification_type' => 'readmission_not_excused',
            'message' => 'Your readmission request was not excused. OSA feedback: '.$reason,
        ]);

        $this->actingAs($osaUser)
            ->get(route('osa.readmissions.show', $readmission->readmission_id))
            ->assertSee($reason);

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertSee($reason)
            ->assertSee('OSA marked this attempt not excused. Contact OSA for guidance.')
            ->assertDontSee('Submit another attempt');
        $this->actingAs($user)
            ->get(route('student.readmissions.create', $enrollment))
            ->assertRedirect(route('student.dashboard'))
            ->assertSessionHas('info');
    }

    public function test_osa_cannot_mark_a_request_not_excused_without_feedback(): void
    {
        [, , , , $drop] = $this->createDroppedStudent();
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'mental_health',
        ]);
        $osaUser = User::factory()->osaStaff()->create();

        $this->actingAs($osaUser)
            ->from(route('osa.readmissions.show', $readmission->readmission_id))
            ->post(route('osa.readmissions.not-excused', $readmission->readmission_id), [])
            ->assertSessionHasErrors('rejection_reason');

        $this->assertDatabaseHas('readmission_requests', [
            'readmission_id' => $readmission->readmission_id,
            'status' => 'pending',
            'rejection_reason' => null,
        ]);
    }

    public function test_osa_lists_attempt_numbers_and_keeps_processed_forms_openable(): void
    {
        [, , , , $drop] = $this->createDroppedStudent();
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'mental_health',
        ]);
        $osaUser = User::factory()->osaStaff()->create();

        $this->actingAs($osaUser)
            ->get(route('osa.readmissions'))
            ->assertSee('Attempt')
            ->assertSee('1');

        $readmission->update([
            'status' => 'rejected',
            'rejection_reason' => 'Please provide more details.',
            'processed_date' => '2026-10-12',
        ]);

        $this->get(route('osa.archive.readmissions'))
            ->assertSee('View attempt 1')
            ->assertSee(route('osa.readmissions.show', $readmission->readmission_id));
    }

    public function test_osa_staff_can_download_a_private_supporting_document(): void
    {
        [, , , , $drop] = $this->createDroppedStudent();
        Storage::fake('local');
        Storage::disk('local')->put('readmission-documents/medical.png', 'private medical image');
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'dental_medical',
        ]);
        $document = $readmission->excuseDocuments()->create([
            'document_type' => 'supporting_document',
            'file_path' => 'readmission-documents/medical.png',
        ]);

        $osaUser = User::factory()->osaStaff()->create();

        $response = $this->actingAs($osaUser)
            ->get(route('osa.readmissions.documents.download', $document));

        $response->assertOk();
        $response->assertHeader('content-disposition', 'attachment; filename=medical.png');
        $response->assertStreamedContent('private medical image');
    }

    public function test_osa_can_preview_a_private_supporting_image_for_a_processed_attempt(): void
    {
        [, , , , $drop] = $this->createDroppedStudent();
        Storage::fake('local');
        $filePath = UploadedFile::fake()->image('medical.png')->store('readmission-documents', 'local');
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'dental_medical',
            'rejection_reason' => 'Please provide more details.',
            'status' => 'rejected',
        ]);
        $document = $readmission->excuseDocuments()->create([
            'document_type' => 'supporting_document',
            'file_path' => $filePath,
        ]);
        $osaUser = User::factory()->osaStaff()->create();

        $this->actingAs($osaUser)
            ->get(route('osa.readmissions.show', $readmission->readmission_id))
            ->assertSee(route('osa.readmissions.documents.preview', $document->document_id))
            ->assertSee('Please provide more details.');

        $this->actingAs($osaUser)
            ->get(route('osa.readmissions.documents.preview', $document->document_id))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_osa_can_preview_pdf_supporting_documents(): void
    {
        [, , , , $drop] = $this->createDroppedStudent();
        Storage::fake('local');
        $filePath = UploadedFile::fake()->create('medical.pdf', 10, 'application/pdf')
            ->store('readmission-documents', 'local');
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'dental_medical',
            'status' => 'rejected',
        ]);
        $document = $readmission->excuseDocuments()->create([
            'document_type' => 'supporting_document',
            'file_path' => $filePath,
        ]);
        $osaUser = User::factory()->osaStaff()->create();

        $response = $this->actingAs($osaUser)
            ->get(route('osa.readmissions.show', $readmission->readmission_id));

        $response->assertSee('<iframe', false)
            ->assertSee(route('osa.readmissions.documents.preview', $document->document_id));
    }

    public function test_osa_can_preview_docx_supporting_documents(): void
    {
        [, , , , $drop] = $this->createDroppedStudent();
        Storage::fake('local');
        Storage::disk('local')->makeDirectory('readmission-documents');
        $filePath = Storage::disk('local')->path('readmission-documents/medical.docx');
        $archive = new \ZipArchive;
        $this->assertSame(true, $archive->open($filePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $archive->addFromString(
            'word/document.xml',
            '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Medical certificate content</w:t></w:r></w:p></w:body></w:document>'
        );
        $archive->close();
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'dental_medical',
            'status' => 'rejected',
        ]);
        $document = $readmission->excuseDocuments()->create([
            'document_type' => 'supporting_document',
            'file_path' => 'readmission-documents/medical.docx',
        ]);
        $osaUser = User::factory()->osaStaff()->create();

        $response = $this->actingAs($osaUser)
            ->get(route('osa.readmissions.show', $readmission->readmission_id));

        $response->assertSee('Download document')
            ->assertSee('Preview')
            ->assertSee(route('osa.readmissions.documents.preview', $document->document_id));

        $this->actingAs($osaUser)
            ->get(route('osa.readmissions.documents.preview', $document))
            ->assertOk()
            ->assertSee('docx-preview')
            ->assertSee('raw=1');

        $this->actingAs($osaUser)
            ->get(route('osa.readmissions.documents.preview', ['document' => $document, 'raw' => 1]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_student_cannot_download_an_osa_only_supporting_document(): void
    {
        [, , , , $drop] = $this->createDroppedStudent();
        Storage::fake('local');
        Storage::disk('local')->put('readmission-documents/medical.png', 'private medical image');
        $readmission = ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'dental_medical',
        ]);
        $document = $readmission->excuseDocuments()->create([
            'document_type' => 'supporting_document',
            'file_path' => 'readmission-documents/medical.png',
        ]);
        $studentUser = User::factory()->create([
            'role' => 'student',
            'email' => fake()->unique()->userName().'@s.ubaguio.edu',
        ]);

        $response = $this->actingAs($studentUser)
            ->get(route('osa.readmissions.documents.download', $document));

        $response->assertRedirect(route('student.dashboard'));
    }

    public function test_student_readmission_mail_shows_only_their_own_request_updates(): void
    {
        [$studentUser, , , , $studentDrop] = $this->createDroppedStudent();
        [, , , , $otherDrop] = $this->createDroppedStudent('F-402');
        ReadmissionRequest::create([
            'drop_id' => $studentDrop->drop_id,
            'reason_code' => 'personal_family',
            'reason_details' => 'My private request details.',
        ]);
        ReadmissionRequest::create([
            'drop_id' => $otherDrop->drop_id,
            'reason_code' => 'mental_health',
            'reason_details' => 'Another student private request details.',
        ]);

        $response = $this->actingAs($studentUser)->get(route('student.mail'));

        $response->assertSee('Readmission mail')
            ->assertSee('My private request details.')
            ->assertSee('awaiting review')
            ->assertDontSee('Another student private request details.');
    }

    public function test_osa_can_download_all_readmissions_as_an_excel_workbook(): void
    {
        [, $firstStudent, , , $firstDrop] = $this->createDroppedStudent();
        [, $secondStudent, , , $secondDrop] = $this->createDroppedStudent('F-402');
        ReadmissionRequest::create([
            'drop_id' => $firstDrop->drop_id,
            'reason_code' => 'personal_family',
            'reason_details' => 'First workbook record.',
        ]);
        ReadmissionRequest::create([
            'drop_id' => $secondDrop->drop_id,
            'reason_code' => 'mental_health',
            'reason_details' => 'Second workbook record.',
        ]);
        Guardian::create([
            'student_id' => $firstStudent->student_id,
            'full_name' => 'Additional Contact',
            'relationship' => 'Guardian',
            'email' => null,
            'phone_number' => '09170000000',
        ]);
        $osaUser = User::factory()->osaStaff()->create();

        $response = $this->actingAs($osaUser)->get(route('osa.readmissions.export'));

        $response->assertOk();
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->baseResponse->headers->get('content-type')
        );
        $this->assertSame(
            realpath(storage_path('app')),
            realpath(dirname($response->baseResponse->getFile()->getPathname()))
        );

        $workbook = $this->readWorkbookXml($response->baseResponse);
        $this->assertSame(true, str_contains($workbook, $firstStudent->student_number));
        $this->assertSame(true, str_contains($workbook, $secondStudent->student_number));
        $this->assertSame(true, str_contains($workbook, 'Mx.'));
        $this->assertSame(true, str_contains($workbook, 'Parent Example'));
        $this->assertSame(true, str_contains($workbook, 'guardian@example.test'));
        $this->assertSame(true, str_contains($workbook, '09171234567'));
        $this->assertSame(false, str_contains($workbook, 'Additional Contact'));
        $this->assertSame(true, str_contains($workbook, 'First workbook record.'));
        $this->assertSame(true, str_contains($workbook, 'Second workbook record.'));
        $this->assertSame(false, str_contains($workbook, 'Channel'));
        $this->assertSame(3, substr_count($workbook, '<row '));
    }

    public function test_osa_can_export_one_readmission_form_without_other_student_data(): void
    {
        [, $firstStudent, , , $firstDrop] = $this->createDroppedStudent();
        [, $secondStudent, , , $secondDrop] = $this->createDroppedStudent('F-402');
        $firstRequest = ReadmissionRequest::create([
            'drop_id' => $firstDrop->drop_id,
            'reason_code' => 'personal_family',
            'reason_details' => 'Selected form details.',
        ]);
        ReadmissionRequest::create([
            'drop_id' => $secondDrop->drop_id,
            'reason_code' => 'mental_health',
            'reason_details' => 'Unrelated form details.',
        ]);
        $osaUser = User::factory()->osaStaff()->create();

        $response = $this->actingAs($osaUser)->get(route('osa.readmissions.export-one', $firstRequest->readmission_id));

        $response->assertOk();
        $workbook = $this->readWorkbookXml($response->baseResponse);
        $this->assertSame(true, str_contains($workbook, $firstStudent->student_number));
        $this->assertSame(true, str_contains($workbook, 'Selected form details.'));
        $this->assertSame(true, str_contains($workbook, 'Mx.'));
        $this->assertSame(true, str_contains($workbook, 'Parent Example'));
        $this->assertSame(true, str_contains($workbook, 'guardian@example.test'));
        $this->assertSame(true, str_contains($workbook, '09171234567'));
        $this->assertSame(false, str_contains($workbook, $secondStudent->student_number));
        $this->assertSame(false, str_contains($workbook, 'Unrelated form details.'));
        $this->assertSame(false, str_contains($workbook, 'Channel'));
    }

    public function test_osa_readmission_report_excel_omits_submission_channel(): void
    {
        [, $student, , , $drop] = $this->createDroppedStudent();
        ReadmissionRequest::create([
            'drop_id' => $drop->drop_id,
            'reason_code' => 'personal_family',
        ]);
        $osaUser = User::factory()->osaStaff()->create();

        $response = $this->actingAs($osaUser)->get(route('osa.reports.readmissions.extract'));

        $response->assertOk();
        $workbook = $this->readWorkbookXml($response->baseResponse);
        $this->assertSame(true, str_contains($workbook, $student->student_number));
        $this->assertSame(false, str_contains($workbook, 'Channel'));
    }

    public function test_students_cannot_download_osa_readmission_exports(): void
    {
        [$studentUser] = $this->createDroppedStudent();

        $this->actingAs($studentUser)
            ->get(route('osa.readmissions.export'))
            ->assertRedirect(route('student.dashboard'));
    }

    private function readWorkbookXml(BinaryFileResponse $response): string
    {
        $path = $response->getFile()->getPathname();
        $archive = new \ZipArchive;
        $opened = $archive->open($path);
        $this->assertSame(true, $opened === true);

        try {
            $worksheet = $archive->getFromName('xl/worksheets/sheet1.xml');
            $this->assertIsString($worksheet);
            $document = new \DOMDocument;
            $this->assertSame(true, $document->loadXML($worksheet));

            return $worksheet;
        } finally {
            $archive->close();
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }

    /**
     * @return array{User, Student, FacultyMember, Enrollment, DroppingTransaction}
     */
    private function createDroppedStudent(string $room = 'F-401'): array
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

        $user = User::factory()->create([
            'role' => 'student',
            'name' => 'Jordan Student',
            'email' => fake()->unique()->userName().'@s.ubaguio.edu',
        ]);
        $student = Student::create([
            'user_id' => $user->user_id,
            'student_number' => fake()->unique()->numerify('2026-####'),
            'last_name' => 'Student',
            'first_name' => 'Jordan',
            'honorifics' => 'Mx.',
            'department' => 'School of Information Technology',
            'year_level' => 2,
            'program' => 'BSIT',
        ]);

        Guardian::create([
            'student_id' => $student->student_id,
            'full_name' => 'Parent Example',
            'relationship' => 'Parent',
            'email' => 'guardian@example.test',
            'phone_number' => '09171234567',
        ]);

        $course = Course::create([
            'faculty_id' => $faculty->faculty_id,
            'school_year_id' => $schoolYear->school_year_id,
            'subject_code' => 'CS 101',
            'course_name' => 'Introduction to Computing',
            'section' => 'CS1A',
            'hours_per_week' => 3,
            'total_semester_hours' => 54,
        ]);
        CourseSchedule::create([
            'course_id' => $course->course_id,
            'day_of_week' => 'Mon',
            'start_time' => '08:30:00',
            'end_time' => '10:00:00',
            'room' => $room,
        ]);

        $enrollment = Enrollment::create([
            'student_id' => $student->student_id,
            'course_id' => $course->course_id,
            'status' => 'dropped',
            'cycle_number' => 1,
        ]);
        $drop = DroppingTransaction::create([
            'enrollment_id' => $enrollment->enrollment_id,
            'dropped_by' => $faculty->faculty_id,
            'absence_hours_at_drop' => 3,
            'sequence_in_cycle' => 1,
            'drop_date' => '2026-10-01',
        ]);

        return [$user, $student, $faculty, $enrollment, $drop];
    }

    private function createAbsence(
        Enrollment $enrollment,
        FacultyMember $faculty,
        string $date,
        ?string $gradingPeriod,
    ): AttendanceRecord {
        return AttendanceRecord::create([
            'enrollment_id' => $enrollment->enrollment_id,
            'recorded_by' => $faculty->faculty_id,
            'session_date' => $date,
            'grading_period' => $gradingPeriod,
            'status' => 'absent',
        ]);
    }
}
