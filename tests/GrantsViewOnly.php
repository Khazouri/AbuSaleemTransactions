<?php

namespace Tests;

use App\Models\Role;
use App\Models\Screen;
use App\Models\ScreenRolePermission;
use App\Models\User;

/**
 * Since 2026-11-21 every seeded reader of the oversight screens may also
 * export them, so "may read, may not carry out a file" is a role made on the
 * Roles screen. This builds one, so the code paths that narrow such a reader
 * stay tested.
 */
trait GrantsViewOnly
{
    protected function grantViewOnly(User $user, string ...$screenCodes): User
    {
        $role = Role::create(['code' => 'C'.fake()->unique()->numerify('##'), 'name_ar' => 'قارئ']);

        foreach ($screenCodes as $code) {
            ScreenRolePermission::create([
                'screen_id' => Screen::where('code', $code)->value('id'),
                'role_id' => $role->id,
                'can_view' => true,
            ]);
        }

        $user->roles()->attach($role->id);

        return $user->fresh();
    }
}
