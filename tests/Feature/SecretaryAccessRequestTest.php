<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\BarangayRbiUpdate;
use App\Models\SecretaryAccessRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SecretaryAccessRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $secretary;
    private array $registration;

    protected function setUp(): void
    {
        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('SQLite is required for isolated account tests.');
        }
        parent::setUp();
        $this->secretary = User::factory()->create([
            'role' => User::ROLE_BARANGAY,
            'barangay_id' => Barangay::where('name', 'Banday')->firstOrFail()->id,
            'email' => 'original@example.org',
            'staff_id' => 'ORIGINAL-ID',
            'password' => 'OriginalPass1!',
        ]);
        $this->registration = [
            'role' => User::ROLE_BARANGAY,
            'barangay_id' => $this->secretary->barangay_id,
            'name' => $this->secretary->name,
            'email' => 'new@example.org',
            'user_id' => 'ORIGINAL-ID',
            'password' => 'RequestedPass2!',
            'password_confirmation' => 'RequestedPass2!',
        ];
    }

    public static function returningLogins(): array
    {
        return [
            'same staff ID' => [[]],
            'same barangay staff ID with a different applicant name and email' => [['name' => 'Incoming Barangay Secretary']],
            'same email' => [['email' => 'ORIGINAL@example.org', 'user_id' => 'NEW-ID']],
            'both changed' => [['previous_login' => 'original-id', 'user_id' => 'NEW-ID']],
        ];
    }

    #[DataProvider('returningLogins')]
    public function test_approval_signs_the_secretary_into_the_original_account_with_its_report(array $overrides): void
    {
        $data = array_replace($this->registration, $overrides);
        $report = BarangayRbiUpdate::create(['barangay_user_id' => $this->secretary->id, 'barangay_name' => 'Banday']);
        $this->post(route('register.store'), $data)->assertRedirect(route('login'))->assertSessionHas('status');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 1);
        $this->assertTrue(Hash::check('OriginalPass1!', $this->secretary->fresh()->password));
        $pending = SecretaryAccessRequest::sole();
        $this->post(route('login.store'), ['login' => $data['user_id'], 'password' => $data['password']])
            ->assertSessionHasErrors('login');

        $admin = User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]);
        $this->actingAs($admin)->get(route('dashboard.municipal'))->assertOk()->assertSee('Review existing-account requests (1)');
        $this->get(route('municipal.approvals.index'))->assertOk()->assertSee($this->secretary->email)
            ->assertSee($data['name'])->assertSee(strtolower($data['email']));
        $this->post(route('municipal.secretary-access.approve', $pending))->assertRedirect();
        $this->assertDatabaseEmpty('secretary_access_requests');
        $this->post(route('logout'));
        $this->post(route('login.store'), ['login' => $data['user_id'], 'password' => $data['password']])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->secretary);
        $this->assertDatabaseHas('users', ['id' => $this->secretary->id, 'email' => strtolower($data['email']), 'approved_by' => $admin->id]);
        $this->get(route('dashboard.barangay'))->assertOk()
            ->assertViewHas('rbiUpdates', fn ($reports) => $reports->contains($report));
    }

    public function test_pending_details_stay_fixed_and_rejection_preserves_original_login(): void
    {
        $this->post(route('register.store'), $this->registration)->assertRedirect(route('login'));
        $pending = SecretaryAccessRequest::sole();
        $this->post(route('register.store'), array_replace($this->registration, ['email' => 'another@example.org']))
            ->assertSessionHasErrors('user_id');
        $this->assertSame($this->registration['email'], $pending->fresh()->email);
        $this->actingAs($this->secretary)->post(route('municipal.secretary-access.approve', $pending))->assertForbidden();
        $this->post(route('logout'));
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]))
            ->post(route('municipal.secretary-access.reject', $pending))->assertRedirect();
        $this->assertDatabaseEmpty('secretary_access_requests');
        $this->post(route('logout'));
        $this->post(route('login.store'), ['login' => $this->secretary->email, 'password' => 'OriginalPass1!'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->secretary);
    }

    public function test_conflicting_identifiers_and_wrong_barangay_do_not_open_requests(): void
    {
        $resident = User::factory()->create();
        $this->post(route('register.store'), array_replace($this->registration, ['email' => $resident->email]))
            ->assertSessionHasErrors('user_id');
        $this->post(route('register.store'), array_replace($this->registration, ['barangay_id' => Barangay::where('name', 'Looc')->firstOrFail()->id]))
            ->assertSessionHasErrors('user_id');
        $this->post(route('register.store'), array_replace($this->registration, ['previous_login' => 'unknown']))
            ->assertSessionHasErrors('user_id');
        $this->assertDatabaseEmpty('secretary_access_requests');
        $this->assertDatabaseCount('users', 2);
    }

    public function test_email_claimed_while_waiting_keeps_the_request_pending_and_the_original_login_intact(): void
    {
        $this->post(route('register.store'), $this->registration)->assertRedirect(route('login'));
        $pending = SecretaryAccessRequest::sole();
        User::factory()->create(['email' => $pending->email]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]))
            ->post(route('municipal.secretary-access.approve', $pending))
            ->assertRedirect()->assertSessionHas('status', fn ($message) => str_contains($message, 'belongs to another account'));
        $this->assertDatabaseHas('secretary_access_requests', ['id' => $pending->id]);
        $this->assertSame($this->secretary->email, $this->secretary->fresh()->email);
        $this->assertTrue(Hash::check('OriginalPass1!', $this->secretary->fresh()->password));
    }

    public function test_municipal_dashboard_and_original_account_remain_available_before_the_migration(): void
    {
        \Illuminate\Support\Facades\Schema::drop('secretary_access_requests');
        $this->post(route('register.store'), $this->registration)->assertSessionHasErrors('user_id');
        $this->assertTrue(Hash::check('OriginalPass1!', $this->secretary->fresh()->password));
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]))
            ->get(route('dashboard.municipal'))->assertOk();
        $this->get(route('municipal.approvals.index'))->assertOk();
    }
}
