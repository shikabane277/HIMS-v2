<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employees') && ! Schema::hasColumn('employees', 'core_employee_id')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->string('core_employee_id', 64)->nullable()->unique()->after('employee_code');
            });
        }

        if (! Schema::hasTable('hr2_employee_sync_batches')) {
            Schema::create('hr2_employee_sync_batches', function (Blueprint $table) {
                $table->id();
                $table->string('batch_id', 100)->unique();
                $table->string('source', 50)->default('hr2');
                $table->unsignedInteger('schema_version')->default(1);
                $table->timestamp('sent_at')->nullable();
                $table->unsignedInteger('received_count')->default(0);
                $table->unsignedInteger('created_count')->default(0);
                $table->unsignedInteger('updated_count')->default(0);
                $table->timestamp('processed_at');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hr2_employee_sync_batches');

        if (Schema::hasTable('employees') && Schema::hasColumn('employees', 'core_employee_id')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->dropUnique(['core_employee_id']);
                $table->dropColumn('core_employee_id');
            });
        }
    }
};
