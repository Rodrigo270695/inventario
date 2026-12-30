<?php

namespace App\Http\Controllers\Admin;

use App\Exports\FixedAssetDetailExport;
use App\Http\Controllers\Controller;
use App\Services\Reports\FixedAssetDetailReport;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportController extends Controller
{
    public function __construct(
        private FixedAssetDetailReport $fixedAssetDetailReport,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeView($request);

        return Inertia::render('admin/reports/index', [
            'canExport' => $this->canExport($request),
        ]);
    }

    public function fixedAssetDetail(Request $request): Response
    {
        $this->authorizeView($request);

        $filters = $this->fixedAssetDetailReport->filtersFromRequest($request);
        $query = $this->fixedAssetDetailReport->query($filters);
        $paginator = $query->paginate($filters['per_page'])->withQueryString();
        $rows = $this->fixedAssetDetailReport->rows($paginator->getCollection(), $filters['cutoff_date']);

        return Inertia::render('admin/reports/fixed-assets-detail', [
            'rows' => $rows,
            'pagination' => [
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'total' => $paginator->total(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'links' => $paginator->linkCollection()->toArray(),
            ],
            'filters' => $filters,
            'canExport' => $this->canExport($request),
            ...$this->fixedAssetDetailReport->catalogs((bool) $filters['include_minor']),
        ]);
    }

    public function exportFixedAssetDetail(Request $request): BinaryFileResponse
    {
        abort_unless($this->canExport($request), 403);

        $filters = $this->fixedAssetDetailReport->filtersFromRequest($request);
        $assets = $this->fixedAssetDetailReport->query($filters)->get();
        $rows = $this->fixedAssetDetailReport->rows($assets, $filters['cutoff_date']);
        $filename = 'reporte-activos-fijos-detallado-'.$filters['cutoff_date'].'.xlsx';

        return Excel::download(
            new FixedAssetDetailExport($rows, $filters['cutoff_date']),
            $filename,
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    private function authorizeView(Request $request): void
    {
        abort_unless($this->canView($request), 403);
    }

    private function canView(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && (
            $user->hasRole('superadmin', 'web')
            || $user->can('reports.view')
            || $user->can('assets.view')
        );
    }

    private function canExport(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && (
            $user->hasRole('superadmin', 'web')
            || $user->can('reports.export')
            || $user->can('assets.export')
        );
    }
}
