<?php

namespace App\Http\Controllers;

use App\Support\Roles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditLogController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->hasRole('admin', 'hr_manager'), 403);

        $query = $this->filteredQuery($request);

        $logs = (clone $query)
            ->orderByDesc('a.timestamp')
            ->orderByDesc('a.chain_seq')
            ->paginate(30)
            ->withQueryString();

        $isSuperAdmin = $request->user()?->isSuperAdmin() ?? false;

        $actions = Schema::hasTable('audit_trails')
            ? DB::table('audit_trails as a')
                ->leftJoin('users as u', 'a.user_id', '=', 'u.id')
                ->when(! $isSuperAdmin, fn ($q) => $q->where(fn ($sub) => $sub->whereNull('u.is_super_admin')->orWhere('u.is_super_admin', false)))
                ->select('a.action')
                ->distinct()
                ->orderBy('a.action')
                ->pluck('a.action')
            : collect();

        $resourceTypes = Schema::hasTable('audit_trails')
            ? DB::table('audit_trails as a')
                ->leftJoin('users as u', 'a.user_id', '=', 'u.id')
                ->when(! $isSuperAdmin, fn ($q) => $q->where(fn ($sub) => $sub->whereNull('u.is_super_admin')->orWhere('u.is_super_admin', false)))
                ->select('a.resource_type')
                ->distinct()
                ->orderBy('a.resource_type')
                ->pluck('a.resource_type')
            : collect();

        $actors = Schema::hasTable('users')
            ? DB::table('users')
                ->when(! $request->user()?->isSuperAdmin(), fn ($q) => $q->where(fn ($sub) => $sub->where('is_super_admin', false)->orWhereNull('is_super_admin')))
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role'])
            : collect();

        $chainHead = Schema::hasTable('system_settings')
            ? DB::table('system_settings')->where('key', 'audit_chain_head')->value('value')
            : null;

        return view('admin.audit-logs', compact('logs', 'actions', 'resourceTypes', 'actors', 'chainHead'));
    }

    public function export(Request $request): StreamedResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $rows = $this->filteredQuery($request)
            ->orderByDesc('a.timestamp')
            ->orderByDesc('a.chain_seq')
            ->limit(10000)
            ->get();

        $filename = 'hims-audit-logs-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Chain Seq',
                'Timestamp',
                'Actor',
                'Actor Email',
                'Action',
                'Resource Type',
                'Resource ID',
                'IP Address',
                'Chain Hash',
            ]);

            foreach ($rows as $row) {
                fputcsv($out, [
                    $row->chain_seq ?? '',
                    $row->timestamp ?? '',
                    $this->safeCsvCell($row->actor_name ?? 'System'),
                    $this->safeCsvCell($row->actor_email ?? ''),
                    $this->safeCsvCell($row->action ?? ''),
                    $this->safeCsvCell($row->resource_type ?? ''),
                    $this->safeCsvCell($row->resource_id ?? ''),
                    $this->safeCsvCell($row->ip_address ?? ''),
                    $this->safeCsvCell($row->chain_hash ?? ''),
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function filteredQuery(Request $request)
    {
        $query = DB::table('audit_trails as a')
            ->leftJoin('users as u', 'a.user_id', '=', 'u.id')
            ->select(
                'a.audit_id',
                'a.chain_seq',
                'a.timestamp',
                'a.user_id',
                'a.employee_id',
                'a.action',
                'a.resource_type',
                'a.resource_id',
                'a.ip_address',
                'a.chain_hash',
                'a.before_state',
                'a.after_state',
                'a.metadata',
                'u.name as actor_name',
                'u.email as actor_email',
                'u.role as actor_role'
            )
            ->when(! $request->user()?->isSuperAdmin(), function ($q) {
                $q->where(function ($sub) {
                    $sub->whereNull('u.is_super_admin')
                        ->orWhere('u.is_super_admin', false);
                });
            });

        if ($action = trim((string) $request->query('action'))) {
            $query->where('a.action', $action);
        }

        if ($resourceType = trim((string) $request->query('resource_type'))) {
            $query->where('a.resource_type', $resourceType);
        }

        if ($userId = trim((string) $request->query('user_id'))) {
            $query->where('a.user_id', $userId);
        }

        if ($from = trim((string) $request->query('from'))) {
            $query->whereDate('a.timestamp', '>=', $from);
        }

        if ($to = trim((string) $request->query('to'))) {
            $query->whereDate('a.timestamp', '<=', $to);
        }

        if ($search = trim((string) $request->query('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('a.action', 'like', "%{$search}%")
                    ->orWhere('a.resource_id', 'like', "%{$search}%")
                    ->orWhere('a.resource_type', 'like', "%{$search}%")
                    ->orWhere('u.name', 'like', "%{$search}%")
                    ->orWhere('u.email', 'like', "%{$search}%");
            });
        }

        return $query;
    }

    private function safeCsvCell(?string $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$str;
        }

        return $str;
    }
}
