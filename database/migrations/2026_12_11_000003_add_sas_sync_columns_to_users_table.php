<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (! Schema::hasColumn('users', 'sas_user_id')) {
                    $table->string('sas_user_id', 100)->nullable()->unique()->after('id');
                }
                if (! Schema::hasColumn('users', 'must_change_password')) {
                    $table->boolean('must_change_password')->default(false)->after('password');
                }
            });
        }

        if (! Schema::hasTable('account_requests')) {
            Schema::create('account_requests', function (Blueprint $table) {
                $table->id();
                $table->string('request_number', 64)->unique();
                $table->string('name');
                $table->string('email');
                $table->string('employee_id', 64)->nullable();
                $table->string('department', 120)->nullable();
                $table->string('requested_role', 50)->default('staff');
                $table->string('status', 30)->default('pending');
                $table->text('rejection_reason')->nullable();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_requests');

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (Schema::hasColumn('users', 'sas_user_id')) {
                    $table->dropUnique(['sas_user_id']);
                    $table->dropColumn('sas_user_id');
                }
                if (Schema::hasColumn('users', 'must_change_password')) {
                    $table->dropColumn('must_change_password');
                }
            });
        }
    }
};
