<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\CommitteeMember;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * CRUD for user accounts (المستخدمون) — Stage 7.
 *
 * Mirrors DepartmentController's shape: a flat, unpaginated list (staff
 * rosters here are small enough for the SPA to hold in memory) and no `show`
 * route, since index() already gives the SPA everything an edit form needs.
 */
class UserController extends Controller
{
    /**
     * Every user with department and roles eager-loaded, so the table and the
     * edit form render without a follow-up request per row.
     */
    public function index(): AnonymousResourceCollection
    {
        $users = User::query()
            ->with(['department', 'roles', 'manager'])
            ->orderBy('name')
            ->get();

        return UserResource::collection($users);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $data = $request->safe()->except('role_ids');
        $data['password'] = Hash::make($data['password']);

        // Stage 103 — every account starts as an employee (user decision
        // 2026-10-04); committee roles come later from «المناصب الفردية».
        $employee = Role::query()->where('code', 'R01')->value('id');

        $user = User::create($data);
        $user->roles()->sync(array_unique([$employee, ...$request->validated('role_ids', [])]));

        return (new UserResource($user->load('department', 'roles', 'manager')))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        $data = $request->safe()->except(['role_ids', 'password']);
        if ($data['is_active'] ?? false) {
            $this->refuseSecondRapporteur($user);
        }

        // A blank/omitted password means "keep the current one" — only hash
        // and assign it when the admin actually typed a replacement.
        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->validated('password'));
        }

        $user->update($data);

        // Sole-holder roles the user holds stay put: unticking one here is not how a
        // post changes hands (CommitteeRoleController is).
        if ($request->has('role_ids')) {
            $heldSoleRoles = $user->roles()->whereIn('roles.id', CommitteeMember::soleRoleIds())->pluck('roles.id')->all();
            $user->roles()->sync(array_unique([...$request->validated('role_ids'), ...$heldSoleRoles]));
        }

        $this->releaseWhatItNoLongerHolds($user);

        return new UserResource($user->load('department', 'roles', 'manager'));
    }

    /**
     * Flip is_active (تفعيل / تعطيل).
     *
     * Blocked against your own account: deactivating yourself with no other
     * System Admin signed in would lock everyone out of the system at once.
     */
    public function toggleActive(Request $request, User $user): UserResource|JsonResponse
    {
        if ($user->is($request->user())) {
            return response()->json([
                'message' => 'لا يمكنك تعطيل حسابك الخاص.',
            ], 422);
        }

        if (! $user->is_active) {
            $this->refuseSecondRapporteur($user);
        }

        $user->update(['is_active' => ! $user->is_active]);
        $this->releaseWhatItNoLongerHolds($user);

        return new UserResource($user->load('department', 'roles', 'manager'));
    }

    /**
     * Soft-delete an account. Same self-protection as toggleActive — removing
     * your own account out from under your own session would be irreversible
     * from the UI you're currently using.
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($user->is($request->user())) {
            return response()->json([
                'message' => 'لا يمكنك حذف حسابك الخاص.',
            ], 422);
        }

        $user->delete();
        $this->releaseWhatItNoLongerHolds($user);

        return response()->json(null, 204);
    }

    /**
     * One مقرر in the system (user decision 2026-10-02). Naming a new one on
     * «المناصب الفردية» takes the role from every former holder, but an account
     * deactivated before that rule may still hold it, so enabling it is what
     * clashes.
     */
    private function refuseSecondRapporteur(User $user): void
    {
        if (! $user->roles()->where('code', CommitteeMember::SEAT_ROLES['rapporteur'])->exists()) {
            return;
        }

        $holder = User::activeRapporteur($user->id);
        if ($holder !== null) {
            throw ValidationException::withMessages([
                'role_ids' => ["يوجد مقرر نشط في النظام بالفعل ({$holder->name})، يجب تعطيله أو نزع الدور منه أولاً."],
            ]);
        }
    }

    /**
     * Drop any department head slot this user no longer qualifies for — the
     * same rule UpdateDepartmentRequest enforces on the way in (an active,
     * live member of that department). A soft delete fires no FK action, so
     * without this the hierarchy view would name someone who has left.
     *
     * A deactivated or deleted account also loses its tokens (Nabd's review,
     * 2026-11-24). AppServiceProvider's Sanctum check already refuses them,
     * but deleting them means re-enabling the account does not bring back a
     * session issued before it was switched off.
     */
    private function releaseWhatItNoLongerHolds(User $user): void
    {
        if (! $user->is_active || $user->trashed()) {
            $user->tokens()->delete();
        }

        Department::query()
            ->where('manager_user_id', $user->id)
            ->when(
                $user->is_active && ! $user->trashed(),
                fn ($query) => $query->where('id', '!=', $user->department_id ?? 0),
            )
            ->update(['manager_user_id' => null]);
    }
}
