<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'sas_approval_status')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('sas_approval_status', 30)->default('approved')->after('sas_user_id');
            });
        }

        if (Schema::hasTable('account_requests') && ! Schema::hasColumn('account_requests', 'user_id')) {
            Schema::table('account_requests', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->nullable()->after('id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('account_requests') && Schema::hasColumn('account_requests', 'user_id')) {
            Schema::table('account_requests', function (Blueprint $table) {
                $table->dropColumn('user_id');
            });
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'sas_approval_status')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('sas_approval_status');
            });
        }
    }
};
