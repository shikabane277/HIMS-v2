<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hr2_attendance_batches')) {
            Schema::create('hr2_attendance_batches', function (Blueprint $table) {
                $table->char('id', 36)->primary();
                $table->string('batch_id', 100)->unique();
                $table->integer('schema_version')->default(1);
                $table->string('source', 50)->default('hr2');
                $table->timestamp('sent_at')->nullable();
                $table->date('period_start');
                $table->date('period_end');
                $table->integer('records_received')->default(0);
                $table->integer('records_imported')->default(0);
                $table->integer('records_unmatched')->default(0);
                $table->string('status', 30)->default('processed');
                $table->json('response_payload')->nullable();
                $table->timestamps();

                $table->index(['period_start', 'period_end']);
            });
        }

        if (! Schema::hasTable('employee_attendance_records')) {
            Schema::create('employee_attendance_records', function (Blueprint $table) {
                $table->char('attendance_id', 36)->primary();
                $table->string('batch_id', 100);
                $table->char('employee_id', 36)->nullable();
                $table->string('core_employee_id', 100);
                $table->string('employee_number', 100)->nullable();
                $table->string('work_email', 255)->nullable();
                $table->date('attendance_date');
                $table->timestamp('check_in_at')->nullable();
                $table->timestamp('check_out_at')->nullable();
                $table->string('status', 40)->default('present');
                $table->integer('late_minutes')->default(0);
                $table->integer('undertime_minutes')->default(0);
                $table->integer('overtime_minutes')->default(0);
                $table->integer('worked_minutes')->default(0);
                $table->integer('night_minutes')->default(0);
                $table->timestamp('shift_start_at')->nullable();
                $table->timestamp('shift_end_at')->nullable();
                $table->json('raw_payload')->nullable();
                $table->timestamps();

                $table->unique(['core_employee_id', 'attendance_date'], 'uq_emp_att_core_date');
                $table->index(['employee_id', 'attendance_date'], 'idx_emp_att_emp_date');
                $table->index('batch_id');
                $table->foreign('employee_id')->references('employee_id')->on('employees')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('hr2_outbound_events')) {
            Schema::create('hr2_outbound_events', function (Blueprint $table) {
                $table->char('id', 36)->primary();
                $table->string('event_id', 100)->unique();
                $table->string('channel', 30); // competency, training, sync
                $table->string('event_type', 60);
                $table->string('core_employee_id', 100)->nullable();
                $table->string('endpoint', 255);
                $table->json('payload');
                $table->string('status', 30)->default('pending'); // pending, sent, failed
                $table->integer('http_status')->nullable();
                $table->text('response_body')->nullable();
                $table->integer('attempts')->default(0);
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();

                $table->index(['channel', 'status']);
                $table->index('core_employee_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hr2_outbound_events');
        Schema::dropIfExists('employee_attendance_records');
        Schema::dropIfExists('hr2_attendance_batches');
    }
};
