<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_shows_google_login_and_signup_links(): void
    {
        $response = $this->get(route('login'));

        $response
            ->assertOk()
            ->assertSee('Username')
            ->assertSee('name="username"', false)
            ->assertSee('Password')
            ->assertSee('Remember me')
            ->assertSee('Sign in')
            ->assertSee('Sign in with Google')
            ->assertSee("Don't have an account?", false)
            ->assertSee('Sign up')
            ->assertSee(route('google.redirect', ['intent' => 'login']), false)
            ->assertSee(route('register'), false);

        $cacheControl = $response->headers->get('Cache-Control');
        $this->assertNotNull($cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringContainsString('must-revalidate', $cacheControl);
        $this->assertStringContainsString('max-age=0', $cacheControl);
    }

    public function test_unauthenticated_users_are_redirected_to_login_from_protected_pages(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->get(route('student.dashboard'))->assertRedirect(route('login'));
        $this->get(route('faculty.dashboard'))->assertRedirect(route('login'));
        $this->get(route('osa.dashboard'))->assertRedirect(route('login'));
        $this->get(route('profile.edit'))->assertRedirect(route('login'));
    }

    public function test_authenticated_student_is_redirected_from_guest_auth_pages(): void
    {
        $student = User::factory()->create();
        $student->student()->create([
            'student_number' => '20254611',
            'first_name' => 'Dwayne',
            'last_name' => 'Hinnong',
        ]);

        $this->actingAs($student)
            ->get(route('login'))
            ->assertRedirect(route('student.dashboard'));

        $this->get(route('register'))
            ->assertRedirect(route('student.dashboard'));
    }

    public function test_student_cannot_access_faculty_or_osa_routes(): void
    {
        $student = User::factory()->create();

        $this->actingAs($student)
            ->get(route('faculty.dashboard'))
            ->assertRedirect(route('student.dashboard'));

        $this->get(route('osa.dashboard'))
            ->assertRedirect(route('student.dashboard'));
    }

    public function test_faculty_and_osa_accounts_reach_their_own_dashboards(): void
    {
        $faculty = User::factory()->faculty()->create();
        $faculty->facultyMember()->create(['full_name' => $faculty->name]);

        $this->actingAs($faculty)
            ->get(route('dashboard'))
            ->assertRedirect(route('faculty.dashboard'));

        $osaStaff = User::factory()->osaStaff()->create();
        $osaStaff->osaStaff()->create();

        $this->actingAs($osaStaff)
            ->get(route('dashboard'))
            ->assertRedirect(route('osa.dashboard'));
    }

    public function test_seeded_demo_faculty_can_use_its_username_and_temporary_password(): void
    {
        $faculty = User::factory()->faculty()->create([
            'email' => 'faculty@e.ubaguio.edu',
            'password' => Hash::make('demo-password'),
        ]);
        $faculty->facultyMember()->create(['full_name' => $faculty->name]);

        $this->post(route('login'), [
            'username' => 'faculty',
            'password' => 'demo-password',
        ])->assertRedirect(route('faculty.dashboard'));

        $this->assertAuthenticatedAs($faculty);
    }

    public function test_seeded_demo_osa_staff_can_use_its_username_and_temporary_password(): void
    {
        $osaStaff = User::factory()->osaStaff()->create([
            'password' => Hash::make('demo-password'),
        ]);
        $osaStaff->osaStaff()->create();

        $this->post(route('login'), [
            'username' => 'osa',
            'password' => 'demo-password',
        ])->assertRedirect(route('osa.dashboard'));

        $this->assertAuthenticatedAs($osaStaff);
    }

    public function test_manual_login_rejects_student_accounts(): void
    {
        $student = User::factory()->create([
            'email' => '20254611@s.ubaguio.edu',
            'password' => Hash::make('demo-password'),
        ]);

        $this->post(route('login'), [
            'username' => $student->email,
            'password' => 'demo-password',
        ])->assertSessionHasErrors('username');

        $this->assertGuest();
    }

    public function test_manual_login_rejects_unconfigured_faculty_accounts(): void
    {
        $faculty = User::factory()->faculty()->create([
            'email' => 'other.faculty@e.ubaguio.edu',
            'password' => Hash::make('demo-password'),
        ]);

        $this->post(route('login'), [
            'username' => $faculty->email,
            'password' => 'demo-password',
        ])->assertSessionHasErrors('username');

        $this->assertGuest();
    }

    public function test_beta_login_authenticates_the_configured_faculty_username(): void
    {
        $accounts = $this->configureBetaPasswordAccounts();
        $account = $accounts[0];
        $faculty = User::factory()->faculty()->create([
            'name' => $account['name'],
            'username' => $account['username'],
            'email' => $account['email'],
            'password' => Hash::make($account['password']),
        ]);
        $faculty->facultyMember()->create(['full_name' => $faculty->name]);

        $this->post(route('login'), [
            'username' => $account['username'],
            'password' => $account['password'],
        ])->assertRedirect(route('faculty.dashboard'));

        $this->assertAuthenticatedAs($faculty);
    }

    public function test_beta_login_authenticates_the_configured_osa_username(): void
    {
        $accounts = $this->configureBetaPasswordAccounts();
        $account = $accounts[1];
        $osaStaff = User::factory()->osaStaff()->create([
            'name' => $account['name'],
            'username' => $account['username'],
            'email' => $account['email'],
            'password' => Hash::make($account['password']),
        ]);
        $osaStaff->osaStaff()->create();

        $this->post(route('login'), [
            'username' => $account['username'],
            'password' => $account['password'],
        ])->assertRedirect(route('osa.dashboard'));

        $this->assertAuthenticatedAs($osaStaff);
    }

    public function test_beta_login_rejects_unconfigured_usernames(): void
    {
        $this->configureBetaPasswordAccounts();

        $this->post(route('login'), [
            'username' => 'unlisted-user',
            'password' => 'beta-test-password',
        ])->assertSessionHasErrors('username');

        $this->assertGuest();
    }

    public function test_configured_password_login_works_when_beta_demo_seeding_is_disabled(): void
    {
        $account = $this->configureBetaPasswordAccounts()[0];
        $faculty = User::factory()->faculty()->create([
            'name' => $account['name'],
            'username' => $account['username'],
            'email' => $account['email'],
            'password' => Hash::make($account['password']),
        ]);
        $faculty->facultyMember()->create(['full_name' => $faculty->name]);
        config(['ub.beta_password_login_enabled' => false]);

        $this->post(route('login'), [
            'username' => $account['username'],
            'password' => $account['password'],
        ])->assertRedirect(route('faculty.dashboard'));

        $this->assertAuthenticatedAs($faculty);
    }

    public function test_login_page_shows_password_login_when_beta_login_is_disabled(): void
    {
        config([
            'ub.beta_password_login_enabled' => false,
        ]);

        $this->get(route('login'))
            ->assertSee('name="username"', false)
            ->assertSee('Sign in with Google');
    }

    public function test_users_can_logout_and_cannot_reopen_dashboard_routes(): void
    {
        $user = User::factory()->create();
        $user->student()->create([
            'student_number' => '20254611',
            'first_name' => 'Dwayne',
            'last_name' => 'Hinnong',
        ]);

        $response = $this->actingAs($user)->post(route('logout'));

        $this->assertGuest();
        $response->assertRedirect(route('login'));
        $this->get(route('student.dashboard'))->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk();
    }

    /**
     * @return array<int, array{username: string, email: string, name: string, password: string, role: string}>
     */
    private function configureBetaPasswordAccounts(): array
    {
        $accounts = [
            [
                'username' => 'faculty-beta',
                'email' => 'faculty.beta@example.test',
                'name' => 'Beta Faculty',
                'password' => 'faculty-beta-test-password',
                'role' => 'faculty',
            ],
            [
                'username' => 'osa-beta',
                'email' => 'osa.beta@example.test',
                'name' => 'Beta OSA Staff',
                'password' => 'osa-beta-test-password',
                'role' => 'osa_staff',
            ],
        ];

        config([
            'ub.beta_password_login_enabled' => true,
            'ub.beta_password_accounts' => $accounts,
        ]);

        return $accounts;
    }
}
