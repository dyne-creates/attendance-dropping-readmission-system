<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PolicyAgreementTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_roles_are_shown_the_agreement_until_they_accept(): void
    {
        foreach (['student', 'faculty', 'osa_staff'] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user)
                ->get(route('profile.edit'))
                ->assertSee('Attendance and readmission policy')
                ->assertSee('name="accepted"', false)
                ->assertSee('Agree and continue');
        }
    }

    public function test_agreement_is_saved_after_the_user_accepts(): void
    {
        $user = User::factory()->create(['role' => 'faculty']);

        $response = $this->actingAs($user)->post(route('policy.accept'), [
            'accepted' => '1',
        ]);

        $response->assertRedirect(route('dashboard'));
        $this->assertNotNull($user->fresh()->policy_accepted_at);
    }

    public function test_precreated_student_sees_policy_then_must_save_honorific(): void
    {
        $user = User::factory()->create([
            'role' => 'student',
            'policy_accepted_at' => null,
        ]);
        $student = Student::create([
            'user_id' => $user->user_id,
            'student_number' => '2026-3001',
            'first_name' => 'Jordan',
            'last_name' => 'Student',
        ]);

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertSee('Attendance and readmission policy')
            ->assertDontSee('Save honorific and continue');

        $this->post(route('policy.accept'), ['accepted' => '1'])
            ->assertRedirect(route('dashboard'));

        $this->get(route('student.dashboard'))
            ->assertSee('Complete your student profile')
            ->assertSee('Honorific')
            ->assertSee('Parent / guardian name')
            ->assertSee('Relationship')
            ->assertSee('Parent / guardian email')
            ->assertSee('Contact number')
            ->assertSee('Save profile and continue');

        $this->from(route('student.dashboard'))
            ->post(route('student.honorifics.store'), [
                'honorifics' => 'Invalid',
                'guardian_full_name' => '',
                'guardian_relationship' => '',
                'guardian_email' => 'not-an-email',
                'guardian_phone_number' => '',
            ])
            ->assertRedirect(route('student.dashboard'))
            ->assertSessionHasErrors([
                'honorifics',
                'guardian_full_name',
                'guardian_relationship',
                'guardian_email',
                'guardian_phone_number',
            ]);

        $this->assertNull($student->fresh()->honorifics);
        $this->assertDatabaseCount('guardians', 0);

        $this->post(route('student.honorifics.store'), [
            'honorifics' => 'Mx.',
            'guardian_full_name' => 'Pat Student',
            'guardian_relationship' => 'Parent',
            'guardian_email' => 'parent@example.test',
            'guardian_phone_number' => '09171234567',
        ])
            ->assertRedirect(route('student.dashboard'));

        $this->assertSame('Mx.', $student->fresh()->honorifics);
        $this->assertDatabaseHas('guardians', [
            'student_id' => $student->student_id,
            'full_name' => 'Pat Student',
            'relationship' => 'Parent',
            'email' => 'parent@example.test',
            'phone_number' => '09171234567',
            'is_verified' => false,
        ]);

        $this->get(route('student.dashboard'))
            ->assertDontSee('Complete your student profile');

        $this->get(route('profile.edit'))
            ->assertSee('Mx.')
            ->assertSee('Pat Student')
            ->assertSee('Parent')
            ->assertSee('parent@example.test')
            ->assertSee('09171234567');
    }

    public function test_student_onboarding_updates_an_existing_email_only_guardian_record(): void
    {
        $user = User::factory()->create([
            'role' => 'student',
            'policy_accepted_at' => now(),
        ]);
        $student = Student::create([
            'user_id' => $user->user_id,
            'student_number' => '2026-3002',
            'first_name' => 'Taylor',
            'last_name' => 'Student',
        ]);
        $guardian = $student->guardians()->create([
            'full_name' => null,
            'relationship' => null,
            'email' => 'parent@example.test',
            'phone_number' => null,
        ]);

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertSee('Complete your student profile')
            ->assertSee('value="parent@example.test"', false);

        $this->post(route('student.honorifics.store'), [
            'honorifics' => 'Ms.',
            'guardian_full_name' => 'Pat Student',
            'guardian_relationship' => 'Guardian',
            'guardian_email' => 'parent.updated@example.test',
            'guardian_phone_number' => '09171234567',
        ])
            ->assertRedirect(route('student.dashboard'));

        $this->assertSame('Ms.', $student->fresh()->honorifics);
        $this->assertSame(1, $student->guardians()->count());
        $this->assertDatabaseHas('guardians', [
            'guardian_id' => $guardian->guardian_id,
            'full_name' => 'Pat Student',
            'relationship' => 'Guardian',
            'email' => 'parent.updated@example.test',
            'phone_number' => '09171234567',
        ]);
    }

    public function test_agreement_cannot_be_accepted_without_checking_the_box(): void
    {
        $user = User::factory()->create(['role' => 'student']);

        $this->actingAs($user)
            ->from(route('profile.edit'))
            ->post(route('policy.accept'))
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrors('accepted');

        $this->assertNull($user->fresh()->policy_accepted_at);
    }
}
