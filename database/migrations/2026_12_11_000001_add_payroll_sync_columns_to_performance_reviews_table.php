<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('performance_reviews', function (Blueprint $table) {
            if (! Schema::hasColumn('performance_reviews', 'payroll_sync_status')) {
                $table->string('payroll_sync_status', 20)->default('not_sent')->after('signed_at');
            }
            if (! Schema::hasColumn('performance_reviews', 'payroll_last_payload_status')) {
                $table->string('payroll_last_payload_status', 20)->nullable()->after('payroll_sync_status');
            }
            if (! Schema::hasColumn('performance_reviews', 'payroll_synced_at')) {
                $table->timestamp('payroll_synced_at')->nullable()->after('payroll_last_payload_status');
            }
            if (! Schema::hasColumn('performance_reviews', 'payroll_last_attempt_at')) {
                $table->timestamp('payroll_last_attempt_at')->nullable()->after('payroll_synced_at');
            }
            if (! Schema::hasColumn('performance_reviews', 'payroll_sync_error')) {
                $table->text('payroll_sync_error')->nullable()->after('payroll_last_attempt_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('performance_reviews', function (Blueprint $table) {
            $columns = array_filter([
                'payroll_sync_status',
                'payroll_last_payload_status',
                'payroll_synced_at',
                'payroll_last_attempt_at',
                'payroll_sync_error',
            ], fn (string $col) => Schema::hasColumn('performance_reviews', $col));

            if (! empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
