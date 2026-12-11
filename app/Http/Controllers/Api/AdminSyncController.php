<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Inbound account synchronization API for HIMS (Security & Administration System).
 *
 * Mounted at `/api/v1/integrations/admin` and authenticated via `X-API-Key`.
 */
class AdminSyncController extends Controller
{
    /**
     * List HR3 user accounts in SAS-compatible format (never exposes password hashes or 2FA secrets).
     */
    public function index(Request $request): JsonResponse
    {
        $query = DB::table('users as u')
            ->leftJoin('employees as e', 'u.employee_id', '=', 'e.employee_id')
            ->leftJoin('departments as d', 'e.department_id', '=', 'd.department_id')
            ->select(
                'u.id',
                'u.sas_user_id',
                'u.name',
                'u.email',
                'u.role',
                'u.is_active',
                'u.locked_until',
                'u.employee_id as employee_uuid',
                'e.employee_code',
                'd.name as department_name'
            )
            ->orderBy('u.id');

        if ($roleFilter = trim((string) $request->query('role', ''))) {
            $normalized = $this->normalizeInboundRole($roleFilter);
            if ($normalized === Roles::ADMIN) {
                $query->whereIn('u.role', Roles::ADMIN_ALIASES);
            } elseif ($normalized !== null) {
                $query->where('u.role', $normalized);
            }
        }

        if ($statusFilter = strtolower(trim((string) $request->query('status', '')))) {
            if ($statusFilter === 'active') {
                $query->where('u.is_active', true);
            } elseif ($statusFilter === 'inactive') {
                $query->where('u.is_active', false);
            }
        }

        $users = $query->get()->map(fn (object $row): array => $this->formatUserRow($row))->values();

        return response()->json([
            'data' => $users,
        ]);
    }

    /**
     * Provision a new HR3 user account from SAS (idempotent on `sas_user_id`).
     * Never accepts or returns passwords; sets a random temporary password and flags `must_change_password`.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sas_user_id' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:150'],
            'role' => ['required', 'string', 'max:60'],
            'employee_id' => ['nullable', 'string', 'max:64'],
            'send_activation_email' => ['nullable', 'boolean'],
        ]);

        $normalizedRole = $this->normalizeInboundRole($validated['role']);
        if ($normalizedRole === null || ! in_array($normalizedRole, Roles::ALL, true)) {
            return response()->json([
                'message' => 'Unsupported role value.',
                'errors' => ['role' => ['Role must map to a valid HR3 role (e.g. administrator, hr_manager, supervisor, training_officer, staff, trainee).']],
            ], 422);
        }

        $email = strtolower(trim($validated['email']));
        $sasUserId = trim($validated['sas_user_id']);
        $employeeUuid = $this->resolveEmployeeUuid($validated['employee_id'] ?? null);

        // Idempotency: return existing linked user if sas_user_id was already provisioned.
        $existing = User::where('sas_user_id', $sasUserId)->first()
            ?? User::where('email', $email)->first();

        if ($existing) {
            $updates = [];
            if ($existing->sas_user_id === null) {
                $updates['sas_user_id'] = $sasUserId;
            }
            if (($existing->sas_approval_status ?? 'approved') !== 'approved') {
                $updates['sas_approval_status'] = 'approved';
                $updates['is_active'] = true;
            }
            if ($updates !== []) {
                $existing->update($updates);
            }

            DB::table('account_requests')
                ->where('user_id', $existing->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'approved',
                    'reviewed_at' => now(),
                    'updated_at' => now(),
                ]);

            $formatted = $this->formatUserModel($existing->fresh());

            return response()->json([
                'external_id' => (string) $existing->id,
                'id' => $existing->id,
                'data' => $formatted,
            ], 200);
        }

        $user = User::create([
            'sas_user_id' => $sasUserId,
            'sas_approval_status' => 'approved',
            'name' => trim($validated['name']),
            'email' => $email,
            'password' => Hash::make(Str::password(24)),
            'must_change_password' => true,
            'role' => $normalizedRole,
            'employee_id' => $employeeUuid,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        AuditTrail::record('sas_user_provisioned', 'users', (string) $user->id, afterState: [
            'sas_user_id' => $sasUserId,
            'email' => $user->email,
            'role' => $user->role,
        ]);

        $sendActivation = array_key_exists('send_activation_email', $validated)
            ? (bool) $validated['send_activation_email']
            : true;

        if ($sendActivation) {
            $this->sendActivationEmail($user);
        }

        $formatted = $this->formatUserModel($user);

        return response()->json([
            'external_id' => (string) $user->id,
            'id' => $user->id,
            'data' => $formatted,
        ], 201);
    }

    /**
     * Update an existing HR3 user account (including active/inactive status for lock/unlock).
     */
    public function update(Request $request, string $externalId): JsonResponse
    {
        $user = User::where('id', $externalId)
            ->orWhere('sas_user_id', $externalId)
            ->first();

        if (! $user) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'department' => ['nullable', 'string', 'max:150'],
            'role' => ['sometimes', 'string', 'max:60'],
            'employee_id' => ['nullable', 'string', 'max:64'],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
        ]);

        $before = ['name' => $user->name, 'email' => $user->email, 'role' => $user->role, 'is_active' => (bool) $user->is_active];
        $updates = [];

        if (array_key_exists('name', $validated)) {
            $updates['name'] = trim($validated['name']);
        }

        if (array_key_exists('email', $validated)) {
            $updates['email'] = strtolower(trim($validated['email']));
        }

        if (array_key_exists('role', $validated)) {
            $normalizedRole = $this->normalizeInboundRole($validated['role']);
            if ($normalizedRole === null || ! in_array($normalizedRole, Roles::ALL, true)) {
                return response()->json([
                    'message' => 'Unsupported role value.',
                    'errors' => ['role' => ['Invalid HR3 role.']],
                ], 422);
            }
            $updates['role'] = $normalizedRole;
        }

        if (array_key_exists('employee_id', $validated)) {
            $updates['employee_id'] = $this->resolveEmployeeUuid($validated['employee_id']);
        }

        if (array_key_exists('status', $validated)) {
            $active = $validated['status'] === 'active';
            $updates['is_active'] = $active;
            if ($active) {
                $updates['sas_approval_status'] = 'approved';
                $updates['locked_until'] = null;
                $updates['failed_login_attempts'] = 0;

                DB::table('account_requests')
                    ->where('user_id', $user->id)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'approved',
                        'reviewed_at' => now(),
                        'updated_at' => now(),
                    ]);
            }
        }

        if ($updates !== []) {
            $user->forceFill($updates)->save();
        }

        AuditTrail::record('sas_user_updated', 'users', (string) $user->id, beforeState: $before, afterState: $updates);

        return response()->json([
            'external_id' => (string) $user->id,
            'id' => $user->id,
            'data' => $this->formatUserModel($user->fresh()),
        ]);
    }

    /**
     * List staff account requests (for SAS Phase 2).
     */
    public function accountRequests(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('status', 'pending'));

        $rows = DB::table('account_requests')
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'data' => $rows,
        ]);
    }

    /**
     * Approve a pending account request by request_number, granting permission for login.
     */
    public function approveAccountRequest(Request $request, string $requestNumber): JsonResponse
    {
        $validated = $request->validate([
            'sas_user_id' => ['nullable', 'string', 'max:100'],
        ]);

        $row = DB::table('account_requests')->where('request_number', $requestNumber)->first();
        if (! $row) {
            return response()->json(['message' => 'Account request not found.'], 404);
        }

        DB::table('account_requests')
            ->where('request_number', $requestNumber)
            ->update([
                'status' => 'approved',
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);

        $user = $row->user_id
            ? User::find($row->user_id)
            : User::where('email', $row->email)->first();

        if ($user) {
            $updates = [
                'sas_approval_status' => 'approved',
                'is_active' => true,
            ];
            if (! empty($validated['sas_user_id'])) {
                $updates['sas_user_id'] = trim($validated['sas_user_id']);
            }
            $user->forceFill($updates)->save();
        }

        AuditTrail::record('sas_account_request_approved', 'account_requests', $requestNumber, afterState: [
            'status' => 'approved',
            'user_id' => $user?->id,
        ]);

        return response()->json([
            'request_number' => $requestNumber,
            'external_id' => $user ? (string) $user->id : null,
            'status' => 'approved',
            'data' => $user ? $this->formatUserModel($user->fresh()) : null,
        ]);
    }

    /**
     * Reject a pending staff account request by request_number.
     */
    public function rejectAccountRequest(Request $request, string $requestNumber): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'rejection_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $row = DB::table('account_requests')->where('request_number', $requestNumber)->first();
        if (! $row) {
            return response()->json(['message' => 'Account request not found.'], 404);
        }

        $reason = $validated['rejection_reason'] ?? $validated['reason'] ?? 'Rejected via HIMS SAS integration.';

        DB::table('account_requests')
            ->where('request_number', $requestNumber)
            ->update([
                'status' => 'rejected',
                'rejection_reason' => $reason,
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);

        $user = $row->user_id
            ? User::find($row->user_id)
            : User::where('email', $row->email)->first();

        if ($user) {
            $user->forceFill([
                'sas_approval_status' => 'rejected',
                'is_active' => false,
            ])->save();
        }

        AuditTrail::record('sas_account_request_rejected', 'account_requests', $requestNumber, afterState: [
            'status' => 'rejected',
            'rejection_reason' => $reason,
            'user_id' => $user?->id,
        ]);

        return response()->json([
            'request_number' => $requestNumber,
            'external_id' => $user ? (string) $user->id : null,
            'status' => 'rejected',
            'rejection_reason' => $reason,
        ]);
    }

    private function normalizeInboundRole(string $role): ?string
    {
        $lower = strtolower(trim($role));
        if ($lower === 'administrator') {
            return Roles::ADMIN;
        }

        return Roles::normalize($lower);
    }

    private function serializeRole(string $role): string
    {
        return Roles::normalize($role) === Roles::ADMIN ? 'administrator' : $role;
    }

    private function resolveEmployeeUuid(?string $employeeIdentifier): ?string
    {
        $clean = trim((string) ($employeeIdentifier ?? ''));
        if ($clean === '') {
            return null;
        }

        $found = DB::table('employees')
            ->where('employee_code', $clean)
            ->orWhere('employee_id', $clean)
            ->value('employee_id');

        return $found ? (string) $found : null;
    }

    private function formatUserModel(User $user): array
    {
        $row = DB::table('users as u')
            ->leftJoin('employees as e', 'u.employee_id', '=', 'e.employee_id')
            ->leftJoin('departments as d', 'e.department_id', '=', 'd.department_id')
            ->where('u.id', $user->id)
            ->select(
                'u.id',
                'u.sas_user_id',
                'u.name',
                'u.email',
                'u.role',
                'u.is_active',
                'u.locked_until',
                'u.employee_id as employee_uuid',
                'e.employee_code',
                'd.name as department_name'
            )
            ->first();

        return $this->formatUserRow($row);
    }

    private function formatUserRow(object $row): array
    {
        $isLocked = ! empty($row->locked_until) && now()->lt($row->locked_until);
        $isActive = (bool) ($row->is_active ?? false) && ! $isLocked;

        return [
            'id' => (int) $row->id,
            'external_id' => (string) $row->id,
            'sas_user_id' => $row->sas_user_id ?? null,
            'name' => $row->name,
            'email' => $row->email,
            'employee_id' => $row->employee_code ?? $row->employee_uuid ?? null,
            'department' => $row->department_name ?? null,
            'role' => $this->serializeRole((string) $row->role),
            'status' => $isActive ? 'active' : 'inactive',
        ];
    }

    private function sendActivationEmail(User $user): void
    {
        try {
            $loginUrl = url('/login');
            $body = "Hello {$user->name},\n\n"
                ."Your HR3 (Performance & Development) account has been provisioned via HIMS Security & Administration System.\n"
                ."Sign in at {$loginUrl} using your email ({$user->email}) and complete your initial password setup.\n";

            Mail::raw($body, function ($message) use ($user) {
                $message->to($user->email)
                    ->subject('[HIMS HR3] Account Activation & Setup');
            });
        } catch (\Throwable $e) {
            Log::warning('Failed to send SAS activation email', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
