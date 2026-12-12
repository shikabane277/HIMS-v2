<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'is_super_admin')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_super_admin')->default(false)->after('role');
            });
        }

        // Skip seeding rows in automated test runs so RefreshDatabase fixtures stay clean.
        if (app()->environment('testing')) {
            return;
        }

        // Provision the Super Admin account (no OTP, no session timeout, full access)
        $email = 'superadmin@hr3.djnrmhs.com';
        $now = now();

        $deptId = DB::table('departments')
            ->where('department_code', 'ADM')
            ->orWhere('department_code', 'HR')
            ->value('department_id');

        if (! $deptId) {
            $deptId = (string) Str::uuid();
            DB::table('departments')->insert([
                'department_id' => $deptId,
                'name' => 'Hospital Administration',
                'department_code' => 'ADM',
                'is_clinical' => false,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roleId = DB::table('roles')->where('role_slug', 'super-admin')->value('role_id');
        if (! $roleId) {
            $roleId = (string) Str::uuid();
            DB::table('roles')->insert([
                'role_id' => $roleId,
                'role_name' => 'Super Administrator',
                'role_slug' => 'super-admin',
                'department_id' => $deptId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $employeeId = DB::table('employees')->where('email', $email)->value('employee_id');
        if (! $employeeId) {
            $employeeId = (string) Str::uuid();
            DB::table('employees')->insert([
                'employee_id' => $employeeId,
                'employee_code' => 'EMP-SUPER-001',
                'first_name' => 'Super',
                'last_name' => 'Admin',
                'email' => $email,
                'department_id' => $deptId,
                'role_id' => $roleId,
                'position_title' => 'System Super Administrator',
                'employment_status' => 'active',
                'hire_date' => $now->toDateString(),
                'is_people_manager' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $existingUser = DB::table('users')->where('email', $email)->first();
        $userPayload = [
            'name' => 'Super Admin',
            'email' => $email,
            'password' => Hash::make('SuperAdmin#2026!'),
            'role' => 'admin',
            'is_super_admin' => true,
            'is_active' => true,
            'employee_id' => $employeeId,
            'email_verified_at' => $now,
            'updated_at' => $now,
        ];

        if (Schema::hasColumn('users', 'sas_approval_status')) {
            $userPayload['sas_approval_status'] = 'approved';
        }

        if ($existingUser) {
            DB::table('users')->where('id', $existingUser->id)->update($userPayload);
        } else {
            $userPayload['created_at'] = $now;
            DB::table('users')->insert($userPayload);
        }
    }

    public function down(): void
    {
        DB::table('users')->where('email', 'superadmin@hr3.djnrmhs.com')->delete();

        if (Schema::hasColumn('users', 'is_super_admin')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('is_super_admin');
            });
        }
    }
};
