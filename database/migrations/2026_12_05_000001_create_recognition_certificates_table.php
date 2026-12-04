<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recognition_certificates', function (Blueprint $table) {
            $table->char('certificate_id', 36)->primary();
            $table->string('certificate_code', 40)->unique();
            $table->char('employee_id', 36);
            $table->string('category', 30); // award | promotion | recognition | course | custom
            $table->string('title', 200);
            $table->string('subtitle', 200)->nullable();
            $table->text('description')->nullable();
            $table->date('issued_date');
            $table->string('issued_by_name', 150)->nullable();
            $table->string('issued_by_title', 150)->nullable();
            $table->string('accent_color', 16)->default('#00a86b');
            $table->string('source_table', 50)->nullable();
            $table->char('source_id', 36)->nullable();
            $table->string('status', 20)->default('issued');
            $table->text('revoked_reason')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index('employee_id');
            $table->index(['category', 'status']);
            $table->index(['source_table', 'source_id']);
            $table->foreign('employee_id')->references('employee_id')->on('employees')->cascadeOnDelete();
        });

        // Backfill existing formal awards
        if (Schema::hasTable('employee_awards') && Schema::hasTable('award_types')) {
            $awards = DB::table('employee_awards as ea')
                ->join('award_types as at', 'ea.award_type_id', '=', 'at.award_type_id')
                ->select('ea.*', 'at.name as award_name', 'at.certificate_title', 'at.certificate_body', 'at.badge_color', 'at.signatory_name', 'at.signatory_title')
                ->get();

            foreach ($awards as $a) {
                DB::table('recognition_certificates')->insert([
                    'certificate_id' => (string) Str::uuid(),
                    'certificate_code' => $a->certificate_code,
                    'employee_id' => $a->employee_id,
                    'category' => 'award',
                    'title' => $a->certificate_title ?: 'Certificate of Recognition',
                    'subtitle' => $a->award_name.($a->period_label ? ' — '.$a->period_label : ''),
                    'description' => $a->citation ?: $a->certificate_body,
                    'issued_date' => $a->awarded_on,
                    'issued_by_name' => $a->signatory_name ?: 'Hospital Director',
                    'issued_by_title' => $a->signatory_title ?: 'Human Resources · HIMS',
                    'accent_color' => $a->badge_color ?: '#00a86b',
                    'source_table' => 'employee_awards',
                    'source_id' => $a->award_id,
                    'status' => $a->status === 'revoked' ? 'revoked' : 'issued',
                    'revoked_reason' => $a->revoked_reason,
                    'revoked_at' => $a->revoked_at,
                    'created_at' => $a->created_at ?? now(),
                    'updated_at' => $a->updated_at ?? now(),
                ]);
            }
        }

        // Backfill existing course completion certificates
        if (Schema::hasTable('certificates') && Schema::hasTable('courses')) {
            $courses = DB::table('certificates as c')
                ->join('courses as cr', 'c.course_id', '=', 'cr.course_id')
                ->select('c.*', 'cr.title as course_title', 'cr.cpd_hours')
                ->get();

            foreach ($courses as $c) {
                $exists = DB::table('recognition_certificates')->where('certificate_code', $c->certificate_code)->exists();
                if ($exists) {
                    continue;
                }
                DB::table('recognition_certificates')->insert([
                    'certificate_id' => (string) Str::uuid(),
                    'certificate_code' => $c->certificate_code,
                    'employee_id' => $c->employee_id,
                    'category' => 'course',
                    'title' => 'Certificate of Completion',
                    'subtitle' => $c->course_title,
                    'description' => 'Successfully completed the required hospital learning course'.(($c->cpd_hours ?? 0) > 0 ? ' ('.$c->cpd_hours.' CPD credit hours).' : '.'),
                    'issued_date' => $c->issued_date,
                    'issued_by_name' => 'Training & Development Officer',
                    'issued_by_title' => 'Learning & CPD · HIMS HR3',
                    'accent_color' => '#0891b2',
                    'source_table' => 'certificates',
                    'source_id' => $c->certificate_id,
                    'status' => 'issued',
                    'created_at' => $c->created_at ?? now(),
                    'updated_at' => $c->updated_at ?? now(),
                ]);
            }
        }

        // Backfill existing promoted succession candidates
        if (Schema::hasTable('succession_candidates') && Schema::hasTable('critical_positions')) {
            $promoted = DB::table('succession_candidates as sc')
                ->join('critical_positions as cp', 'sc.position_id', '=', 'cp.position_id')
                ->where('sc.status', 'promoted')
                ->select('sc.*', 'cp.position_title')
                ->get();

            foreach ($promoted as $p) {
                $date = $p->promoted_at ? \Carbon\Carbon::parse($p->promoted_at) : now();
                DB::table('recognition_certificates')->insert([
                    'certificate_id' => (string) Str::uuid(),
                    'certificate_code' => 'PROMO-'.$date->format('Y').'-'.strtoupper(Str::random(6)),
                    'employee_id' => $p->employee_id,
                    'category' => 'promotion',
                    'title' => 'Certificate of Promotion',
                    'subtitle' => $p->position_title,
                    'description' => 'Confirmed promotion to '.$p->position_title.' following hospital succession readiness evaluation.',
                    'issued_date' => $date->toDateString(),
                    'issued_by_name' => 'Human Resources Director',
                    'issued_by_title' => 'Succession & Talent Management · HIMS HR3',
                    'accent_color' => '#7c3aed',
                    'source_table' => 'succession_candidates',
                    'source_id' => $p->candidate_id,
                    'status' => 'issued',
                    'created_at' => $p->promoted_at ?? now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // Backfill existing approved recognition posts
        if (Schema::hasTable('recognition_posts')) {
            $posts = DB::table('recognition_posts as rp')
                ->leftJoin('recognition_badges as b', 'rp.badge_id', '=', 'b.badge_id')
                ->leftJoin('employees as a', 'rp.author_id', '=', 'a.employee_id')
                ->where('rp.moderation_status', 'approved')
                ->select('rp.*', 'b.badge_name', 'b.badge_color', 'a.first_name as author_first', 'a.last_name as author_last')
                ->get();

            foreach ($posts as $post) {
                $date = $post->created_at ? \Carbon\Carbon::parse($post->created_at) : now();
                $authorName = trim(($post->author_first ?? '').' '.($post->author_last ?? '')) ?: 'Colleague';
                DB::table('recognition_certificates')->insert([
                    'certificate_id' => (string) Str::uuid(),
                    'certificate_code' => 'APP-'.$date->format('Y').'-'.strtoupper(Str::random(6)),
                    'employee_id' => $post->recipient_id,
                    'category' => 'recognition',
                    'title' => 'Certificate of Appreciation',
                    'subtitle' => $post->badge_name ?: 'Hospital Values Recognition',
                    'description' => $post->message,
                    'issued_date' => $date->toDateString(),
                    'issued_by_name' => $authorName,
                    'issued_by_title' => 'Peer & Supervisor Recognition · HIMS',
                    'accent_color' => $post->badge_color ?: '#00a86b',
                    'source_table' => 'recognition_posts',
                    'source_id' => $post->post_id,
                    'status' => 'issued',
                    'created_at' => $post->created_at ?? now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('recognition_certificates');
    }
};
