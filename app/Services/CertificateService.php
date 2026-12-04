<?php

namespace App\Services;

use App\Support\AuditTrail;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Unified Recognition Certificate registry.
 *
 * Every formal award, promotion, peer/supervisor appreciation, course completion,
 * and manually issued HR certificate gets a record here with a unique code and
 * PDF download support.
 */
class CertificateService
{
    public const CATEGORIES = [
        'award' => 'Award & Milestone',
        'promotion' => 'Promotion',
        'recognition' => 'Appreciation & Badge',
        'course' => 'Course Completion',
        'custom' => 'Special Recognition',
    ];

    public const CODE_PREFIXES = [
        'award' => 'AWD',
        'promotion' => 'PROMO',
        'recognition' => 'APP',
        'course' => 'CERT',
        'custom' => 'REC',
    ];

    public const DEFAULT_COLORS = [
        'award' => '#00a86b',
        'promotion' => '#7c3aed',
        'recognition' => '#059669',
        'course' => '#0284c7',
        'custom' => '#b45309',
    ];

    public function __construct(private NotificationService $notifications) {}

    /**
     * Issue (or update existing source-linked) certificate and return its certificate_code.
     */
    public function issue(
        string $employeeId,
        string $category,
        string $title,
        ?string $subtitle = null,
        ?string $description = null,
        ?string $issuedDate = null,
        ?string $issuedByName = null,
        ?string $issuedByTitle = null,
        ?string $accentColor = null,
        ?string $sourceTable = null,
        ?string $sourceId = null,
        ?string $preferredCode = null,
        bool $notify = false,
    ): string {
        if ($sourceTable && $sourceId) {
            $existing = DB::table('recognition_certificates')
                ->where('source_table', $sourceTable)
                ->where('source_id', $sourceId)
                ->first();

            if ($existing) {
                DB::table('recognition_certificates')
                    ->where('certificate_id', $existing->certificate_id)
                    ->update([
                        'title' => $title,
                        'subtitle' => $subtitle,
                        'description' => $description,
                        'status' => 'issued',
                        'revoked_reason' => null,
                        'revoked_at' => null,
                        'updated_at' => now(),
                    ]);

                return $existing->certificate_code;
            }
        }

        $date = $issuedDate ? Carbon::parse($issuedDate) : now();
        $code = $preferredCode ?: $this->generateCode($category, $date);
        $certId = (string) Str::uuid();

        DB::table('recognition_certificates')->insert([
            'certificate_id' => $certId,
            'certificate_code' => $code,
            'employee_id' => $employeeId,
            'category' => $category,
            'title' => $title,
            'subtitle' => $subtitle,
            'description' => $description,
            'issued_date' => $date->toDateString(),
            'issued_by_name' => $issuedByName ?: 'Human Resources Director',
            'issued_by_title' => $issuedByTitle ?: 'Hospital Information & Management System · HR3',
            'accent_color' => $accentColor ?: (self::DEFAULT_COLORS[$category] ?? '#00a86b'),
            'source_table' => $sourceTable,
            'source_id' => $sourceId,
            'status' => 'issued',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditTrail::record('certificate_issued', 'recognition_certificates', $certId, afterState: [
            'certificate_code' => $code,
            'employee_id' => $employeeId,
            'category' => $category,
            'title' => $title,
        ]);

        if ($notify) {
            $this->notifications->notify(
                $employeeId,
                'certificate_issued',
                'New certificate issued: '.$title,
                'Your '.$title.($subtitle ? ' ('.$subtitle.')' : '').' is ready to view and download as PDF under Recognition → Certificates.',
                'recognition_certificates',
                $certId,
            );
        }

        return $code;
    }

    /**
     * Revoke a certificate by its certificate_id.
     */
    public function revoke(string $certificateId, string $reason): void
    {
        $cert = DB::table('recognition_certificates')->where('certificate_id', $certificateId)->first();
        abort_if(! $cert, 404);

        DB::table('recognition_certificates')->where('certificate_id', $certificateId)->update([
            'status' => 'revoked',
            'revoked_reason' => $reason,
            'revoked_at' => now(),
            'updated_at' => now(),
        ]);

        AuditTrail::record('certificate_revoked', 'recognition_certificates', $certificateId,
            beforeState: ['status' => $cert->status],
            afterState: ['status' => 'revoked', 'reason' => $reason]);
    }

    /**
     * Revoke any source-linked certificate (e.g., when an award is revoked or post is hidden).
     */
    public function revokeBySource(string $sourceTable, string $sourceId, string $reason): void
    {
        $cert = DB::table('recognition_certificates')
            ->where('source_table', $sourceTable)
            ->where('source_id', $sourceId)
            ->first();

        if (! $cert || $cert->status === 'revoked') {
            return;
        }

        $this->revoke($cert->certificate_id, $reason);
    }

    /**
     * Restore a source-linked certificate (e.g., when a moderated post is re-approved).
     */
    public function restoreBySource(string $sourceTable, string $sourceId): void
    {
        DB::table('recognition_certificates')
            ->where('source_table', $sourceTable)
            ->where('source_id', $sourceId)
            ->update([
                'status' => 'issued',
                'revoked_reason' => null,
                'revoked_at' => null,
                'updated_at' => now(),
            ]);
    }

    /**
     * Find a full certificate record joined with employee & department details by code.
     */
    public function findByCode(string $code): ?object
    {
        return DB::table('recognition_certificates as rc')
            ->join('employees as e', 'rc.employee_id', '=', 'e.employee_id')
            ->leftJoin('departments as d', 'e.department_id', '=', 'd.department_id')
            ->where('rc.certificate_code', $code)
            ->select(
                'rc.*',
                'e.first_name',
                'e.last_name',
                'e.employee_code',
                'e.position_title',
                'd.name as department_name'
            )
            ->first();
    }

    private function generateCode(string $category, Carbon $date): string
    {
        $prefix = self::CODE_PREFIXES[$category] ?? 'REC';

        do {
            $code = $prefix.'-'.$date->format('Y').'-'.strtoupper(Str::random(6));
        } while (DB::table('recognition_certificates')->where('certificate_code', $code)->exists());

        return $code;
    }
}
