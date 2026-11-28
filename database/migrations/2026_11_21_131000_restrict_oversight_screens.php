<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nabd's security review (2026-11-21): every role could read the audit log,
 * with every user's name and email, and the reports and registers screens.
 * The user narrowed all three to R06/R07 (R08 keeps every screen).
 *
 * ScreenRolePermissionSeeder already says so for a fresh install, but a full
 * reseed resets every customised grant, so an existing database (production
 * on Nabd's server) is corrected cell by cell here instead.
 */
return new class extends Migration
{
    private const SCREENS = ['audit_log', 'reports', 'registers'];

    private const KEPT_ROLES = ['R06', 'R07', 'R08'];

    public function up(): void
    {
        DB::table('screen_role_permissions')
            ->whereIn('screen_id', DB::table('screens')->whereIn('code', self::SCREENS)->select('id'))
            ->whereNotIn('role_id', DB::table('roles')->whereIn('code', self::KEPT_ROLES)->select('id'))
            ->update(['can_view' => false, 'can_print' => false, 'can_export' => false]);
    }

    /** Not reversible: which roles held these grants before is not recorded. */
    public function down(): void {}
};
