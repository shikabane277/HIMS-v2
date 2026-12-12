<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmployeesDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private string $deptMed;

    private string $deptSurg;

    private string $roleId;

    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deptMed = (string) Str::uuid();
        $this->deptSurg = (string) Str::uuid();

        DB::table('departments')->insert([
            [
                'department_id' => $this->deptMed,
                'name' => 'Cardiology',
                'department_code' => 'CAR',
                'is_clinical' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'department_id' => $this->deptSurg,
                'name' => 'Ambulatory Care',
                'department_code' => 'AMB',
                'is_clinical' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->roleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'role_id' => $this->roleId,
            'role_name' => 'Physician',
            'role_slug' => 'physician',
            'department_id' => $this->deptMed,
            'is_clinical' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->adminUser = User::factory()->create([
            'role' => 'hr_manager',
            'is_active' => true,
        ]);
    }

    private function createEmployee(string $first, string $last, string $code, string $deptId, string $hireDate): void
    {
        DB::table('employees')->insert([
            'employee_id' => (string) Str::uuid(),
            'employee_code' => $code,
            'first_name' => $first,
            'last_name' => $last,
            'email' => strtolower($code) . '@hospital.test',
            'department_id' => $deptId,
            'role_id' => $this->roleId,
            'hire_date' => $hireDate,
            'employment_status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_employees_pagination_uses_bootstrap_five_without_oversized_tailwind_svgs(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->createEmployee(
                'Staff',
                sprintf('Member%02d', $i),
                sprintf('EMP-%03d', $i),
                $this->deptMed,
                '2024-01-01'
            );
        }

        $response = $this->actingAs($this->adminUser)->get(route('employees.index'));

        $response->assertOk();
        $response->assertSee('class="pagination"', false);
        $response->assertDontSee('class="w-5 h-5"', false);
    }

    public function test_employees_department_filter_and_full_name_search_work(): void
    {
        $this->createEmployee('Alice', 'Zephyr', 'EMP-101', $this->deptMed, '2024-02-01');
        $this->createEmployee('Bob', 'Alpha', 'EMP-102', $this->deptSurg, '2024-03-01');

        $deptResp = $this->actingAs($this->adminUser)
            ->get(route('employees.index', ['department' => $this->deptSurg]));

        $deptResp->assertOk();
        $deptResp->assertSee('Bob Alpha');
        $deptResp->assertDontSee('Alice Zephyr');
        $deptResp->assertSee('value="' . $this->deptSurg . '" selected', false);

        $searchResp = $this->actingAs($this->adminUser)
            ->get(route('employees.index', ['q' => 'Alice Zephyr']));

        $searchResp->assertOk();
        $searchResp->assertSee('Alice Zephyr');
        $searchResp->assertDontSee('Bob Alpha');
    }

    public function test_employees_sort_options_order_results(): void
    {
        $this->createEmployee('Alice', 'Alpha', 'EMP-200', $this->deptMed, '2021-01-10');
        $this->createEmployee('Zack', 'Zephyr', 'EMP-100', $this->deptSurg, '2025-05-15');

        $descResp = $this->actingAs($this->adminUser)
            ->get(route('employees.index', ['sort' => 'name_desc']));
        $descResp->assertOk();
        $descResp->assertSeeInOrder(['Zack Zephyr', 'Alice Alpha']);

        $hireDescResp = $this->actingAs($this->adminUser)
            ->get(route('employees.index', ['sort' => 'hire_desc']));
        $hireDescResp->assertOk();
        $hireDescResp->assertSeeInOrder(['Zack Zephyr', 'Alice Alpha']);

        $deptResp = $this->actingAs($this->adminUser)
            ->get(route('employees.index', ['sort' => 'department']));
        $deptResp->assertOk();
        $deptResp->assertSeeInOrder(['Ambulatory Care', 'Cardiology']);

        $codeResp = $this->actingAs($this->adminUser)
            ->get(route('employees.index', ['sort' => 'code']));
        $codeResp->assertOk();
        $codeResp->assertSeeInOrder(['EMP-100', 'EMP-200']);
    }
}
