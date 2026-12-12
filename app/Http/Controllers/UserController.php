<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\AccountStatus;
use App\Support\AuditTrail;
use App\Support\Roles;
use App\Support\SystemSettings;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $viewer = $request->user();
        $query = User::visibleTo($viewer);

        if ($search = trim((string) $request->input('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($role = $request->input('role')) {
            $query->where('role', $role);
        }

        $sort = $request->input('sort', 'latest');
        if ($sort === 'name') {
            $query->orderBy('name');
        } else {
            $query->orderByDesc('created_at')->orderByDesc('id');
        }

        $users = $query->paginate(25)->withQueryString();
        $total = User::visibleTo($viewer)->count();

        $employees = DB::table('employees')
            ->whereNotIn('employee_id', function ($q) {
                $q->select('employee_id')->from('users')->whereNotNull('employee_id');
            })
            ->orderBy('first_name')
            ->get();

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'total' => $total,
                'stats' => [
                    'total' => $total,
                    'admins' => User::visibleTo($viewer)->whereIn('role', Roles::ADMIN_ALIASES)->count(),
                    'managers' => User::visibleTo($viewer)->whereIn('role', ['hr_manager', 'supervisor'])->count(),
                    'locked' => User::visibleTo($viewer)->whereNotNull('locked_until')->where('locked_until', '>', now())->count(),
                ],
                'users' => $users->items(),
                'html' => view('users._table_rows', compact('users'))->render(),
                'pagination_html' => $users->hasPages() ? (string) $users->links() : '',
            ]);
        }

        $aiIncludeComments = SystemSettings::aiIncludeComments();
        $aiRedactNames = SystemSettings::aiRedactNames();

        $roleCounts = User::visibleTo($viewer)->selectRaw('role, COUNT(*) as c')->groupBy('role')->pluck('c', 'role');

        return view('users.index', compact('users', 'total', 'employees', 'aiIncludeComments', 'aiRedactNames', 'roleCounts'));
    }

    public function create()
    {
        $employees = DB::table('employees')
            ->whereNotIn('employee_id', function ($q) {
                $q->select('employee_id')->from('users')->whereNotNull('employee_id');
            })
            ->orderBy('first_name')
            ->get();

        return view('users.create', compact('employees'));
    }

    public function store(Request $request)
    {
        $email = strtolower(trim((string) $request->email));
        $employeeId = $request->filled('employee_id') ? trim((string) $request->employee_id) : null;
        $request->merge([
            'email' => $email,
            'employee_id' => $employeeId,
        ]);

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
            'password' => ['required', 'confirmed', Password::min(8)],
            'role' => ['required', Rule::in(array_merge(Roles::ALL, [Roles::ADMIN_SLUG]))],
            // Trainees (students, interns, orientees) must have an end date.
            'access_expires_at' => ['nullable', 'required_if:role,trainee', 'date', 'after:today'],
            'employee_id' => 'nullable|string|exists:employees,employee_id|unique:users,employee_id',
        ]);

        if ($validator->fails()) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'message' => $validator->errors()->first(),
                    'errors' => $validator->errors(),
                ], 422);
            }
            $validator->validate();
        }

        try {
            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'role' => Roles::normalize($request->role),
                'access_expires_at' => $request->filled('access_expires_at') ? Carbon::parse($request->access_expires_at)->endOfDay() : null,
                'employee_id' => $employeeId,
                'email_verified_at' => now(),
                'is_active' => false,
                'sas_approval_status' => 'pending',
            ]);

            $this->recordAndNotifySasAccountRequest($user);

            AuditTrail::record('create_user', 'users', (string) $user->id, afterState: [
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'sas_approval_status' => 'pending',
                'access_expires_at' => optional($user->access_expires_at)->toDateString(),
            ]);
        } catch (QueryException $e) {
            $msg = $e->getMessage();
            $code = $e->getCode();
            $driverCode = $e->errorInfo[1] ?? null;

            if ($code == 23000 || $driverCode == 1062) {
                if (str_contains($msg, 'users_email_unique') || str_contains($msg, 'email')) {
                    if ($request->wantsJson() || $request->ajax()) {
                        return response()->json([
                            'message' => 'A user with this email address already exists.',
                            'errors' => ['email' => ['A user with this email address already exists.']],
                        ], 422);
                    }
                    throw ValidationException::withMessages([
                        'email' => 'A user with this email address already exists.',
                    ]);
                }
                if (str_contains($msg, 'users_employee_id_unique') || str_contains($msg, 'employee_id')) {
                    if ($request->wantsJson() || $request->ajax()) {
                        return response()->json([
                            'message' => 'This employee already has an associated user account.',
                            'errors' => ['employee_id' => ['This employee already has an associated user account.']],
                        ], 422);
                    }
                    throw ValidationException::withMessages([
                        'employee_id' => 'This employee already has an associated user account.',
                    ]);
                }
            }

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'message' => 'Database error while creating user: '.$e->getMessage(),
                ], 500);
            }

            throw $e;
        } catch (\Throwable $e) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'message' => 'Failed to create user: '.$e->getMessage(),
                ], 500);
            }

            throw $e;
        }

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => "User \"{$user->name}\" created and sent to HIMS Admin System (SAS) for approval before it can log in.",
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role,
                    'is_active' => (bool) $user->is_active,
                    'sas_approval_status' => $user->sas_approval_status,
                    'sas_user_id' => $user->sas_user_id,
                    'employee_id' => $user->employee_id,
                ],
                'stats' => [
                    'total' => User::visibleTo($request->user())->count(),
                    'admins' => User::visibleTo($request->user())->whereIn('role', Roles::ADMIN_ALIASES)->count(),
                    'managers' => User::visibleTo($request->user())->whereIn('role', ['hr_manager', 'supervisor'])->count(),
                    'locked' => User::visibleTo($request->user())->whereNotNull('locked_until')->where('locked_until', '>', now())->count(),
                ],
            ]);
        }

        return redirect()->route('users.index')->with('success', "User \"{$request->name}\" created and sent to HIMS Admin System (SAS) for approval before it can log in.");
    }

    public function edit(User $user)
    {
        abort_if($user->isSuperAdmin() && ! auth()->user()?->isSuperAdmin(), 404);
        $employees = DB::table('employees')
            ->where(function ($q) use ($user) {
                $q->whereNotIn('employee_id', function ($sq) {
                    $sq->select('employee_id')->from('users')->whereNotNull('employee_id');
                })->orWhere('employee_id', $user->employee_id);
            })
            ->orderBy('first_name')
            ->get();

        return view('users.edit', compact('user', 'employees'));
    }

    public function update(Request $request, User $user)
    {
        abort_if($user->isSuperAdmin() && ! $request->user()?->isSuperAdmin(), 404);
        $email = strtolower(trim((string) $request->email));
        $request->merge(['email' => $email]);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => "required|string|email|max:255|unique:users,email,{$user->id}",
            'role' => ['required', Rule::in(array_merge(Roles::ALL, [Roles::ADMIN_SLUG]))],
            // Trainees (students, interns, orientees) must have an end date.
            'access_expires_at' => ['nullable', 'required_if:role,trainee', 'date', 'after:today'],
            'employee_id' => "nullable|string|exists:employees,employee_id|unique:users,employee_id,{$user->id}",
        ]);

        if ($user->isAdmin() && Roles::normalize($request->role) !== Roles::ADMIN && $this->adminCount() <= 1) {
            return back()->withInput()->with('error',
                'This is the only administrator account. Promote another user to admin before changing this one.');
        }

        $beforeState = $user->toArray();

        try {
            $user->update([
                'name' => $request->name,
                'email' => $request->email,
                'role' => Roles::normalize($request->role),
                'access_expires_at' => $request->filled('access_expires_at') ? Carbon::parse($request->access_expires_at)->endOfDay() : null,
                'employee_id' => $request->employee_id ?: null,
            ]);

            if ($request->filled('password')) {
                $request->validate(['password' => ['confirmed', Password::min(8)]]);
                $user->update(['password' => Hash::make($request->password)]);
            }
        } catch (QueryException $e) {
            $msg = $e->getMessage();
            $code = $e->getCode();
            $driverCode = $e->errorInfo[1] ?? null;

            if ($code == 23000 || $driverCode == 1062) {
                if (str_contains($msg, 'users_email_unique') || str_contains($msg, 'email')) {
                    throw ValidationException::withMessages([
                        'email' => 'A user with this email address already exists.',
                    ]);
                }
                if (str_contains($msg, 'users_employee_id_unique') || str_contains($msg, 'employee_id')) {
                    throw ValidationException::withMessages([
                        'employee_id' => 'This employee already has an associated user account.',
                    ]);
                }
            }

            throw $e;
        }

        AuditTrail::record('update_user', 'users', (string) $user->id, beforeState: $beforeState, afterState: [
            'name' => $request->name,
            'email' => $request->email,
            'role' => $request->role,
        ]);

        return redirect()->route('users.index')->with('success', "User \"{$user->name}\" updated.");
    }

    public function unlockAccount($id)
    {
        abort_if(User::where('id', $id)->where('is_super_admin', true)->exists() && ! auth()->user()?->isSuperAdmin(), 404);
        DB::table('users')->where('id', $id)->update([
            'locked_until' => null,
            'failed_login_attempts' => 0,
            'updated_at' => now(),
        ]);

        AuditTrail::record('user_account_unlocked', 'users', (string) $id);

        return back()->with('success', 'User account unlocked successfully.');
    }

    public function updateAiSettings(Request $request)
    {
        $request->validate([
            'ai_include_comments' => ['nullable', 'in:0,1'],
            'ai_redact_names' => ['nullable', 'in:0,1'],
        ]);

        $includeComments = $request->input('ai_include_comments', '0');
        $redactNames = $request->input('ai_redact_names', '1');

        DB::table('system_settings')->updateOrInsert(
            ['key' => 'ai_include_comments'],
            ['value' => $includeComments === '1' ? '1' : '0', 'updated_at' => now()]
        );
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'ai_redact_names'],
            ['value' => $redactNames === '0' ? '0' : '1', 'updated_at' => now()]
        );

        AuditTrail::record('ai_privacy_settings_updated', 'system_settings', 'ai_settings');

        $target = $request->input('redirect_to') === 'system-administration'
            ? route('settings.system-administration')
            : route('users.index');

        return redirect()->to($target)->with('success', 'AI Data-Sharing & Privacy Settings updated successfully.');
    }

    public function updateRecordAccessPassword(Request $request)
    {
        $request->validate([
            'current_admin_password' => ['required', 'current_password'],
            'record_access_password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $newHash = Hash::make($request->input('record_access_password'));

        DB::table('system_settings')->updateOrInsert(
            ['key' => 'record_access_password_hash'],
            ['value' => $newHash, 'updated_at' => now()]
        );

        AuditTrail::record('record_access_password_rotated', 'system_settings', 'record_access_password_hash');

        $target = $request->input('redirect_to') === 'system-administration'
            ? route('settings.system-administration')
            : route('users.index');

        return redirect()->to($target)->with('success', 'Record Access Password successfully updated and rotated.');
    }

    public function auditHistory(Request $request)
    {
        $resourceType = $request->query('resource_type');
        $resourceId = $request->query('resource_id');

        $logs = DB::table('audit_trails as a')
            ->leftJoin('users as u', 'a.user_id', '=', 'u.id')
            ->when(! $request->user()?->isSuperAdmin(), function ($q) {
                $q->where(function ($sub) {
                    $sub->whereNull('u.is_super_admin')
                        ->orWhere('u.is_super_admin', false);
                });
            })
            ->when($resourceType, fn ($q) => $q->where('a.resource_type', $resourceType))
            ->when($resourceId, fn ($q) => $q->where('a.resource_id', $resourceId))
            ->select('a.*', 'u.name as actor_name')
            ->orderByDesc('a.timestamp')
            ->limit(50)
            ->get();

        return response()->json(['data' => $logs]);
    }

    public function exportAuditTrail(Request $request)
    {
        abort(404, 'CSV export has been removed from the system.');
    }

    public function destroy(User $user)
    {
        abort_if($user->isSuperAdmin() && ! auth()->user()?->isSuperAdmin(), 404);
        if ($user->id === auth()->id()) {
            return back()->with('error', 'You cannot delete your own account.');
        }

        if ($user->isAdmin() && $this->adminCount() <= 1) {
            return back()->with('error',
                'This is the only administrator account and cannot be deleted.');
        }

        $name = $user->name;
        $user->delete();

        return redirect()->route('users.index')->with('success', "User \"{$name}\" deleted.");
    }

    public function toggleActive($id)
    {
        $user = User::findOrFail($id);
        abort_if($user->isSuperAdmin() && ! auth()->user()?->isSuperAdmin(), 404);
        if ($user->id === auth()->id()) {
            return back()->with('error', 'You cannot deactivate your own account.');
        }

        if ($user->isAdmin() && $user->is_active && $this->adminCount() <= 1) {
            return back()->with('error', 'This is the only active administrator account and cannot be deactivated.');
        }

        $newStatus = ! (bool) ($user->is_active ?? true);
        if ($newStatus && ($user->sas_approval_status ?? 'approved') !== 'approved') {
            return back()->with('error', 'This account cannot be activated until it is approved by the HIMS Admin System (SAS).');
        }
        $user->is_active = $newStatus;
        $user->save();

        if (! $newStatus) {
            // Remembered devices would otherwise skip 2FA on reactivation.
            AccountStatus::revokeTrustedDevices([$user->id]);
        }

        AuditTrail::record('user_account_status_toggled', 'users', (string) $user->id, afterState: [
            'is_active' => $newStatus,
            'user_id' => $user->id,
            'email' => $user->email,
        ]);

        return back()->with('success', "Account for {$user->name} has been ".($newStatus ? 'activated.' : 'deactivated.'));
    }

    private function adminCount(): int
    {
        return User::visibleTo(null)->whereIn('role', Roles::ADMIN_ALIASES)->where('is_active', true)->count();
    }

    private function recordAndNotifySasAccountRequest(User $user): void
    {
        $employeeCode = null;
        $departmentName = null;

        if ($user->employee_id && Schema::hasTable('employees')) {
            $emp = DB::table('employees as e')
                ->leftJoin('departments as d', 'e.department_id', '=', 'd.department_id')
                ->where('e.employee_id', $user->employee_id)
                ->select('e.employee_code', 'd.name as department_name')
                ->first();
            $employeeCode = $emp->employee_code ?? null;
            $departmentName = $emp->department_name ?? null;
        }

        $requestNumber = 'REQ-HR3-'.$user->id;
        if (Schema::hasTable('account_requests')) {
            DB::table('account_requests')->updateOrInsert(
                ['request_number' => $requestNumber],
                [
                    'user_id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'employee_id' => $employeeCode ?? $user->employee_id,
                    'department' => $departmentName,
                    'requested_role' => $user->role === Roles::ADMIN ? 'administrator' : $user->role,
                    'status' => 'pending',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }

        $baseUrl = trim((string) config('services.hims_sas.base_url', ''));
        $apiKey = trim((string) config('services.hims_sas.api_key', ''));
        if ($baseUrl !== '' && $apiKey !== '') {
            try {
                Http::withHeaders(['X-API-Key' => $apiKey])
                    ->acceptJson()
                    ->asJson()
                    ->timeout(5)
                    ->post(rtrim($baseUrl, '/').'/account-requests', [
                        'request_number' => $requestNumber,
                        'external_id' => (string) $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'employee_id' => $employeeCode ?? $user->employee_id,
                        'department' => $departmentName,
                        'role' => $user->role === Roles::ADMIN ? 'administrator' : $user->role,
                        'status' => 'pending',
                    ]);
            } catch (\Throwable $e) {
                Log::warning('Failed to notify HIMS SAS of new HR3 account request', [
                    'request_number' => $requestNumber,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
