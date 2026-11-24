<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Request;
use App\Models\RequestStatus;
use App\Models\RequestType;
use App\Models\Role;
use App\Models\Screen;
use App\Models\ScreenRolePermission;
use App\Models\User;
use App\Models\WorkflowStage;
use App\Models\WorkflowTransition;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Nabd's security review (2026-11-21): the audit log named every user to
 * every role, and the oversight screens gave org-wide figures to R01.
 */
class SecurityReviewTest extends TestCase
{
    use RefreshDatabase;

    private const OVERSIGHT_ROUTES = [
        '/api/audit-logs',
        '/api/audit-logs/filters',
        '/api/reports/requests',
        '/api/reports/performance/indicators',
        '/api/registers',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_the_oversight_screens_are_closed_to_the_working_roles(): void
    {
        foreach (['R01', 'R02', 'R03', 'R11', 'R12'] as $code) {
            $user = $this->userWithRole($code);

            foreach (self::OVERSIGHT_ROUTES as $uri) {
                $this->actingAs($user, 'sanctum')->getJson($uri)
                    ->assertForbidden();
            }
        }

        foreach (['R06', 'R07', 'R08'] as $code) {
            $user = $this->userWithRole($code);

            foreach (self::OVERSIGHT_ROUTES as $uri) {
                $this->actingAs($user, 'sanctum')->getJson($uri)
                    ->assertOk();
            }
        }
    }

    /** A database seeded before the fix is corrected by the migration, not a reseed. */
    public function test_the_migration_takes_the_wide_grants_back_from_an_existing_database(): void
    {
        $everyone = Role::where('code', 'R01')->value('id');
        $minister = Role::where('code', 'R06')->value('id');

        foreach (['audit_log', 'reports', 'registers'] as $code) {
            ScreenRolePermission::updateOrCreate(
                ['screen_id' => Screen::where('code', $code)->value('id'), 'role_id' => $everyone],
                ['can_view' => true, 'can_print' => true, 'can_export' => true],
            );
        }

        (require database_path('migrations/2026_11_21_131000_restrict_oversight_screens.php'))->up();

        $employee = $this->userWithRole('R01');
        foreach (['audit_log', 'reports', 'registers'] as $code) {
            foreach (['can_view', 'can_print', 'can_export'] as $action) {
                $this->assertFalse($employee->hasScreenPermission($code, $action), "{$code}.{$action}");
            }
        }

        $this->assertTrue(ScreenRolePermission::where('role_id', $minister)
            ->where('screen_id', Screen::where('code', 'audit_log')->value('id'))
            ->value('can_view'));
    }

    /**
     * A rule naming no role and neither the manager nor the filer names nobody.
     * No seeded rule has that shape and the designer refuses one, so this only
     * keeps a hand-edited row from opening a file to every account.
     */
    public function test_a_rule_with_no_actor_shows_the_file_to_nobody_and_lets_nobody_use_it(): void
    {
        $stage = WorkflowStage::where('code', 'administrative_routing')->firstOrFail();
        WorkflowTransition::create([
            'from_stage_id' => $stage->id,
            'to_stage_id' => $stage->id,
            'action' => 'custom_open',
            'required_role_id' => null,
            'requires_submitter_manager' => false,
            'requires_creator' => false,
            'set_status_id' => RequestStatus::where('code', 'in_review')->value('id'),
            'is_exception' => true,
            'requires_comment' => false,
            'order_no' => 90,
        ]);

        $owner = $this->userWithRole('R01');
        $file = Request::create([
            'intake_receipt_number' => 'PM-RCV/'.now()->format('Y').'/'.fake()->unique()->numberBetween(100000, 999999),
            'title' => 'ملف بمسار بلا منفذ',
            'department_id' => Department::where('code', 'ADM')->value('id'),
            'request_type_id' => RequestType::where('code', 'PROM')->value('id'),
            'status_id' => RequestStatus::where('code', 'in_review')->value('id'),
            'current_stage_id' => $stage->id,
            'created_by_user_id' => $owner->id,
            'submitted_at' => now(),
        ]);

        $this->actingAs($this->userWithRole('R01'), 'sanctum')
            ->getJson("/api/requests/{$file->id}")
            ->assertNotFound();

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/requests/{$file->id}/transition", ['action' => 'custom_open'])
            ->assertStatus(422);
    }

    /**
     * Nabd (2026-11-24): a token issued before the account was deactivated
     * still answered 200, because is_active was checked only at sign-in.
     */
    public function test_a_token_stops_working_once_its_account_is_deactivated_or_deleted(): void
    {
        foreach (['deactivated' => fn (User $u) => $u->update(['is_active' => false]),
            'deleted' => fn (User $u) => $u->delete()] as $case => $end) {
            $user = $this->userWithRole('R01');
            $token = $user->createToken('test')->plainTextToken;
            $this->withToken($token)->getJson('/api/auth/me')->assertOk();

            $end($user);
            $this->app['auth']->forgetGuards();

            $this->withToken($token)->getJson('/api/auth/me')
                ->assertUnauthorized();
        }
    }

    public function test_deactivating_or_deleting_an_account_on_the_users_screen_revokes_its_tokens(): void
    {
        $admin = User::where('email', 'admin@abusaleem.test')->firstOrFail();

        $deactivated = $this->userWithRole('R01');
        $deactivated->createToken('test');
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/users/{$deactivated->id}/toggle-active")->assertOk();
        $this->assertSame(0, $deactivated->tokens()->count());

        $deleted = $this->userWithRole('R01');
        $deleted->createToken('test');
        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/users/{$deleted->id}")->assertNoContent();
        $this->assertSame(0, $deleted->tokens()->count());
    }

    private function userWithRole(string $roleCode): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach(Role::where('code', $roleCode)->value('id'));

        return $user;
    }
}
