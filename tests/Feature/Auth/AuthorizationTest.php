<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\Document;
use App\Models\ServiceCase;
use App\Models\User;
use App\Models\WorkflowRun;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private int $officerCounter = 0;

    private function admin(): User
    {
        return User::factory()->create([
            'name' => 'Admin User',
            'email' => 'admin-'.uniqid().'@example.com',
            'role' => 'admin',
        ]);
    }

    private function officer(): User
    {
        $this->officerCounter++;

        return User::factory()->create([
            'name' => 'Officer User',
            'email' => 'officer-'.$this->officerCounter.'-'.uniqid().'@example.com',
            'role' => 'officer',
        ]);
    }

    public function test_unauthenticated_user_cannot_access_protected_route(): void
    {
        $response = $this->get('/');

        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_officer_can_access_protected_route(): void
    {
        $user = $this->officer();

        $response = $this->actingAs($user)->get('/');

        $response->assertStatus(200);
    }

    public function test_authenticated_admin_can_access_protected_route(): void
    {
        $user = $this->admin();

        $response = $this->actingAs($user)->get('/');

        $response->assertStatus(200);
    }

    public function test_officer_can_create_consultation(): void
    {
        $user = $this->officer();

        $this->assertTrue($user->can('create', ServiceCase::class));
    }

    public function test_admin_cannot_create_consultation(): void
    {
        $user = $this->admin();

        $this->assertFalse($user->can('create', ServiceCase::class));
    }

    public function test_admin_can_view_any_case(): void
    {
        $admin = $this->admin();
        $otherOfficer = $this->officer();

        $case = ServiceCase::create([
            'user_id' => $otherOfficer->id,
            'title' => 'Test Case',
            'situation' => 'Test situation',
            'status' => 'open',
        ]);

        $this->assertTrue($admin->can('view', $case));
    }

    public function test_officer_cannot_view_another_officers_case(): void
    {
        $owner = $this->officer();
        $intruder = $this->officer();

        $case = ServiceCase::create([
            'user_id' => $owner->id,
            'title' => 'Test Case',
            'situation' => 'Test situation',
            'status' => 'open',
        ]);

        $this->assertFalse($intruder->can('view', $case));
    }

    public function test_officer_can_view_own_case(): void
    {
        $user = $this->officer();

        $case = ServiceCase::create([
            'user_id' => $user->id,
            'title' => 'Test Case',
            'situation' => 'Test situation',
            'status' => 'open',
        ]);

        $this->assertTrue($user->can('view', $case));
    }

    public function test_officer_can_approve_own_run(): void
    {
        $user = $this->officer();
        $case = ServiceCase::create([
            'user_id' => $user->id,
            'title' => 'Test Case',
            'situation' => 'Test situation',
            'status' => 'open',
        ]);
        $run = WorkflowRun::create([
            'case_id' => $case->id,
            'run_uuid' => 'test-run-uuid-1',
            'correlation_id' => 'GSC-CORR-TEST1',
            'run_type' => 'officer',
            'current_state' => 'PENDING_APPROVAL',
            'created_at' => now(),
        ]);
        $run->load('serviceCase');

        $this->assertTrue($user->can('approve', $run));
    }

    public function test_officer_cannot_approve_another_officers_run(): void
    {
        $owner = $this->officer();
        $intruder = $this->officer();

        $case = ServiceCase::create([
            'user_id' => $owner->id,
            'title' => 'Test Case',
            'situation' => 'Test situation',
            'status' => 'open',
        ]);
        $run = WorkflowRun::create([
            'case_id' => $case->id,
            'run_uuid' => 'test-run-uuid-2',
            'correlation_id' => 'GSC-CORR-TEST2',
            'run_type' => 'officer',
            'current_state' => 'PENDING_APPROVAL',
            'created_at' => now(),
        ]);
        $run->load('serviceCase');

        $this->assertFalse($intruder->can('approve', $run));
    }

    public function test_admin_can_view_any_document(): void
    {
        $admin = $this->admin();

        $this->assertTrue($admin->can('viewAny', Document::class));
    }

    public function test_officer_cannot_view_any_document(): void
    {
        $officer = $this->officer();

        $this->assertFalse($officer->can('viewAny', Document::class));
    }

    public function test_unauthorized_action_is_rejected_server_side(): void
    {
        $intruder = $this->officer();
        $owner = $this->officer();

        $case = ServiceCase::create([
            'user_id' => $owner->id,
            'title' => 'Test Case',
            'situation' => 'Test situation',
            'status' => 'open',
        ]);

        // Attempting to authorize an action the intruder is not permitted for
        // must throw an AuthorizationException, not silently succeed.
        $this->expectException(AuthorizationException::class);

        Gate::forUser($intruder)->authorize('view', $case);
    }
}
