<?php

namespace App\Http\Controllers;

use App\Services\CertificateService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Dedicated Recognition Certificates hub: lists certificates issued to the
 * signed-in user (and visible staff), lets Admin/HR issue or revoke
 * certificates directly, and streams downloadable A4 landscape PDFs.
 */
class RecognitionCertificateController extends Controller
{
    public function __construct(private CertificateService $certificates) {}

    public function index(Request $request)
    {
        $user = auth()->user();
        $canIssue = $user->can('manage-recognition');
        $employeeId = $this->currentEmployeeId();
        $category = $request->query('category');
        $status = $request->query('status');
        $search = trim((string) $request->query('q', ''));

        $myCertificates = $employeeId
            ? DB::table('recognition_certificates as rc')
                ->join('employees as e', 'rc.employee_id', '=', 'e.employee_id')
                ->leftJoin('departments as d', 'e.department_id', '=', 'd.department_id')
                ->where('rc.employee_id', $employeeId)
                ->when($category && array_key_exists($category, CertificateService::CATEGORIES), fn ($q) => $q->where('rc.category', $category))
                ->when($status === 'revoked', fn ($q) => $q->where('rc.status', 'revoked'), fn ($q) => $q->where('rc.status', 'issued'))
                ->when($search !== '', function ($q) use ($search) {
                    $like = '%'.$search.'%';
                    $q->where(fn ($sub) => $sub
                        ->where('rc.certificate_code', 'like', $like)
                        ->orWhere('rc.title', 'like', $like)
                        ->orWhere('rc.subtitle', 'like', $like));
                })
                ->select('rc.*', 'e.first_name', 'e.last_name', 'e.employee_code', 'd.name as department_name')
                ->orderByDesc('rc.issued_date')
                ->orderByDesc('rc.created_at')
                ->get()
            : collect();

        $baseQuery = DB::table('recognition_certificates as rc')
            ->join('employees as e', 'rc.employee_id', '=', 'e.employee_id')
            ->leftJoin('departments as d', 'e.department_id', '=', 'd.department_id')
            ->select('rc.*', 'e.first_name', 'e.last_name', 'e.employee_code', 'd.name as department_name');

        $visibleCertificates = $this->scopeToVisibleEmployees($baseQuery, 'e.employee_id')
            ->when($category && array_key_exists($category, CertificateService::CATEGORIES), fn ($q) => $q->where('rc.category', $category))
            ->when($status === 'revoked', fn ($q) => $q->where('rc.status', 'revoked'), fn ($q) => $q->where('rc.status', 'issued'))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.$search.'%';
                $q->where(fn ($sub) => $sub
                    ->where('rc.certificate_code', 'like', $like)
                    ->orWhere('rc.title', 'like', $like)
                    ->orWhere('rc.subtitle', 'like', $like)
                    ->orWhere('e.first_name', 'like', $like)
                    ->orWhere('e.last_name', 'like', $like)
                    ->orWhere('e.employee_code', 'like', $like));
            })
            ->orderByDesc('rc.issued_date')
            ->orderByDesc('rc.created_at')
            ->paginate(20)
            ->withQueryString();

        $employees = $canIssue
            ? DB::table('employees as e')
                ->leftJoin('departments as d', 'e.department_id', '=', 'd.department_id')
                ->whereIn('e.employment_status', ['active', 'probationary', 'on_leave'])
                ->orderBy('e.last_name')
                ->get(['e.employee_id', 'e.first_name', 'e.last_name', 'e.employee_code', 'd.name as department_name'])
            : collect();

        $statsQuery = $this->scopeToVisibleEmployees(
            DB::table('recognition_certificates as rc')
                ->join('employees as e', 'rc.employee_id', '=', 'e.employee_id')
                ->where('rc.status', 'issued'),
            'e.employee_id'
        );

        return view('recognition.certificates.index', [
            'myCertificates' => $myCertificates,
            'certificates' => $visibleCertificates,
            'categories' => CertificateService::CATEGORIES,
            'canIssue' => $canIssue,
            'employees' => $employees,
            'currentEmployeeId' => $employeeId,
            'stats' => [
                'total_issued' => (clone $statsQuery)->count(),
                'my_count' => $myCertificates->where('status', 'issued')->count(),
                'promotions_count' => (clone $statsQuery)->where('rc.category', 'promotion')->count(),
                'recognitions_count' => (clone $statsQuery)->whereIn('rc.category', ['award', 'recognition', 'custom'])->count(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'employee_id' => ['required', 'string', 'exists:employees,employee_id'],
            'category' => ['required', Rule::in(array_keys(CertificateService::CATEGORIES))],
            'title' => ['required', 'string', 'max:200'],
            'subtitle' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'issued_date' => ['nullable', 'date'],
            'issued_by_name' => ['nullable', 'string', 'max:150'],
            'issued_by_title' => ['nullable', 'string', 'max:150'],
            'accent_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $code = $this->certificates->issue(
            employeeId: $data['employee_id'],
            category: $data['category'],
            title: $data['title'],
            subtitle: $data['subtitle'] ?? null,
            description: $data['description'] ?? null,
            issuedDate: $data['issued_date'] ?? null,
            issuedByName: $data['issued_by_name'] ?? null,
            issuedByTitle: $data['issued_by_title'] ?? null,
            accentColor: $data['accent_color'] ?? null,
            notify: true,
        );

        return redirect()
            ->route('recognition.certificates.index')
            ->with('success', "Certificate {$code} issued and ready for PDF download.");
    }

    public function show(string $code)
    {
        $cert = $this->certificates->findByCode($code);
        abort_if(! $cert, 404, 'Certificate not found.');
        $this->authorizeEmployeeAccess($cert->employee_id);

        return view('recognition.certificates.show', [
            'cert' => $cert,
            'verifyUrl' => route('recognition.certificates.show', $cert->certificate_code),
        ]);
    }

    public function pdf(string $code)
    {
        $cert = $this->certificates->findByCode($code);
        abort_if(! $cert, 404, 'Certificate not found.');
        $this->authorizeEmployeeAccess($cert->employee_id);

        $pdf = Pdf::loadView('recognition.certificates.pdf', [
            'cert' => $cert,
        ])->setPaper('a4', 'landscape');

        return $pdf->download($cert->certificate_code.'.pdf');
    }

    public function revoke(Request $request, string $id)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $this->certificates->revoke($id, $data['reason']);

        return back()->with('success', 'Certificate revoked.');
    }
}
