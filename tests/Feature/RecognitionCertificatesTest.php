<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AwardService;
use App\Services\CertificateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class RecognitionCertificatesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'hr_manager']);
    }

    public function test_learning_certificates_route_redirects_to_recognition_certificates(): void
    {
        $response = $this->actingAs($this->admin)->get('/learning/certificates');
        $response->assertRedirect(route('recognition.certificates.index'));
    }

    public function test_recognition_certificates_page_loads_successfully(): void
    {
        $response = $this->actingAs($this->admin)->get(route('recognition.certificates.index'));
        $response->assertStatus(200);
        $response->assertSee('Issued Certificates');
        $response->assertSee('My Issued Certificates');
        $response->assertSee('Certificates');
        $response->assertSee(route('recognition.certificates.index'));
    }

    public function test_learning_tabs_do_not_contain_certificates_tab(): void
    {
        $response = $this->actingAs($this->admin)->get(route('learning.index'));
        $response->assertStatus(200);
        $response->assertDontSee('data-icon="bi bi-patch-check"');
    }

    public function test_admin_can_issue_view_download_pdf_and_revoke_certificate_while_staff_cannot_issue(): void
    {
        $deptId = (string) Str::uuid();
        DB::table('departments')->insert([
            'department_id' => $deptId,
            'name' => 'Nursing Services',
            'department_code' => 'NS',
            'is_clinical' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $roleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'role_id' => $roleId,
            'role_name' => 'Staff Nurse',
            'role_slug' => 'staff_nurse_'.Str::random(4),
            'department_id' => $deptId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $empId = (string) Str::uuid();
        DB::table('employees')->insert([
            'employee_id' => $empId,
            'employee_code' => 'EMP-9001',
            'first_name' => 'Elena',
            'last_name' => 'Reyes',
            'email' => 'elena.reyes@hospital.test',
            'department_id' => $deptId,
            'role_id' => $roleId,
            'position_title' => 'Staff Nurse',
            'employment_status' => 'active',
            'hire_date' => '2023-01-10',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $staffUser = User::factory()->create([
            'role' => 'staff',
            'employee_id' => $empId,
        ]);

        // Other unrelated staff employee
        $otherEmpId = (string) Str::uuid();
        DB::table('employees')->insert([
            'employee_id' => $otherEmpId,
            'employee_code' => 'EMP-9002',
            'first_name' => 'Marco',
            'last_name' => 'Santos',
            'email' => 'marco.santos@hospital.test',
            'department_id' => $deptId,
            'role_id' => $roleId,
            'position_title' => 'Staff Nurse',
            'employment_status' => 'active',
            'hire_date' => '2024-01-10',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherUser = User::factory()->create([
            'role' => 'staff',
            'employee_id' => $otherEmpId,
        ]);

        // Staff cannot issue certificates directly
        $this->actingAs($staffUser)
            ->post(route('recognition.certificates.store'), [
                'employee_id' => $empId,
                'category' => 'custom',
                'title' => 'Self Certificate',
            ])
            ->assertStatus(403);

        // Admin issues certificate directly
        $this->actingAs($this->admin)
            ->post(route('recognition.certificates.store'), [
                'employee_id' => $empId,
                'category' => 'custom',
                'title' => 'Certificate of Excellence',
                'subtitle' => 'Outstanding Patient Care',
                'description' => 'Awarded for compassionate nursing care.',
            ])
            ->assertRedirect(route('recognition.certificates.index'))
            ->assertSessionHas('success');

        $cert = DB::table('recognition_certificates')->where('employee_id', $empId)->first();
        $this->assertNotNull($cert);
        $this->assertSame('issued', $cert->status);
        $this->assertStringStartsWith('REC-', $cert->certificate_code);

        // Recipient views their dedicated Recognition Certificates page and sees it
        $this->actingAs($staffUser)
            ->get(route('recognition.certificates.index'))
            ->assertOk()
            ->assertSee($cert->certificate_code)
            ->assertSee('Outstanding Patient Care')
            ->assertSee(route('recognition.certificates.pdf', $cert->certificate_code));

        // Recipient can preview and download real PDF
        $this->actingAs($staffUser)
            ->get(route('recognition.certificates.show', $cert->certificate_code))
            ->assertOk()
            ->assertSee('Elena Reyes');

        $pdfResponse = $this->actingAs($staffUser)
            ->get(route('recognition.certificates.pdf', $cert->certificate_code));
        $pdfResponse->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfResponse->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF-', $pdfResponse->getContent());

        // Unrelated staff member cannot view or download another person's certificate
        $this->actingAs($otherUser)
            ->get(route('recognition.certificates.show', $cert->certificate_code))
            ->assertStatus(403);
        $this->actingAs($otherUser)
            ->get(route('recognition.certificates.pdf', $cert->certificate_code))
            ->assertStatus(403);

        // Admin can revoke certificate
        $this->actingAs($this->admin)
            ->post(route('recognition.certificates.revoke', $cert->certificate_id), [
                'reason' => 'Issued in error to wrong employee.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('recognition_certificates', [
            'certificate_id' => $cert->certificate_id,
            'status' => 'revoked',
        ]);
    }

    public function test_recognition_post_and_award_automatically_generate_certificates(): void
    {
        $deptId = (string) Str::uuid();
        DB::table('departments')->insert([
            'department_id' => $deptId,
            'name' => 'Emergency Medicine',
            'department_code' => 'EM',
            'is_clinical' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $roleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'role_id' => $roleId,
            'role_name' => 'Physician',
            'role_slug' => 'physician_'.Str::random(4),
            'department_id' => $deptId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $authorId = (string) Str::uuid();
        $recipientId = (string) Str::uuid();
        foreach ([
            [$authorId, 'EMP-9010', 'Ana', 'Cruz', 'ana.cruz@hospital.test'],
            [$recipientId, 'EMP-9011', 'Luis', 'Tan', 'luis.tan@hospital.test'],
        ] as [$id, $code, $fn, $ln, $email]) {
            DB::table('employees')->insert([
                'employee_id' => $id,
                'employee_code' => $code,
                'first_name' => $fn,
                'last_name' => $ln,
                'email' => $email,
                'department_id' => $deptId,
                'role_id' => $roleId,
                'position_title' => 'Physician',
                'employment_status' => 'active',
                'hire_date' => '2022-05-01',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $authorUser = User::factory()->create(['role' => 'staff', 'employee_id' => $authorId]);

        $this->actingAs($authorUser)
            ->post(route('recognition.posts.store'), [
                'recipient_id' => $recipientId,
                'message' => 'Thank you for leading the emergency triage response!',
                'is_public' => '1',
            ])
            ->assertRedirect(route('recognition.index'));

        $this->assertDatabaseHas('recognition_certificates', [
            'employee_id' => $recipientId,
            'category' => 'recognition',
            'source_table' => 'recognition_posts',
            'status' => 'issued',
        ]);

        // Formal award also creates and revokes linked certificate
        $typeId = (string) Str::uuid();
        DB::table('award_types')->insert([
            'award_type_id' => $typeId,
            'name' => 'Safety Star',
            'category' => 'excellence',
            'badge_icon' => 'bi-award',
            'badge_color' => '#00a86b',
            'certificate_title' => 'Safety Excellence',
            'points_value' => 25,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $awardId = app(AwardService::class)->issue($typeId, $recipientId, 'Zero safety incidents.');
        $this->assertDatabaseHas('recognition_certificates', [
            'employee_id' => $recipientId,
            'category' => 'award',
            'source_table' => 'employee_awards',
            'source_id' => $awardId,
            'status' => 'issued',
        ]);

        app(AwardService::class)->revoke($awardId, 'Revoked for test verification.');
        $this->assertDatabaseHas('recognition_certificates', [
            'source_table' => 'employee_awards',
            'source_id' => $awardId,
            'status' => 'revoked',
        ]);
    }
}
