<?php

namespace App\Http\Controllers\Admin;

use App\Exports\FixedAssetDetailExport;
use App\Exports\InvoiceSummaryExport;
use App\Exports\SunatFixedAssetBookExport;
use App\Http\Controllers\Controller;
use App\Services\Reports\FixedAssetDetailReport;
use App\Services\Reports\InvoiceSummaryReport;
use App\Services\Reports\SunatFixedAssetBookReport;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportController extends Controller
{
    public function __construct(
        private FixedAssetDetailReport $fixedAssetDetailReport,
        private InvoiceSummaryReport $invoiceSummaryReport,
        private SunatFixedAssetBookReport $sunatFixedAssetBookReport,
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
        $rows = $this->fixedAssetDetailReport->rows($paginator->getCollection(), $filters);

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
            ...$this->fixedAssetDetailReport->catalogs($filters),
        ]);
    }

    public function exportFixedAssetDetail(Request $request): BinaryFileResponse
    {
        abort_unless($this->canExport($request), 403);

        $filters = $this->fixedAssetDetailReport->filtersFromRequest($request);
        $assets = $this->fixedAssetDetailReport->query($filters)->get();
        $rows = $this->fixedAssetDetailReport->rows($assets, $filters);
        $filename = 'reporte-activos-fijos-detallado-'.$filters['period_from'].'-'.$filters['period_to'].'.xlsx';

        return Excel::download(
            new FixedAssetDetailExport($rows, $filters),
            $filename,
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    public function invoiceSummary(Request $request): Response
    {
        $this->authorizeView($request);

        $filters = $this->invoiceSummaryReport->filtersFromRequest($request);
        $result = $this->invoiceSummaryReport->paginate($filters, $request);

        return Inertia::render('admin/reports/invoice-summary', [
            'rows' => $result['rows'],
            'totals' => $result['totals'],
            'pagination' => $result['pagination'],
            'filters' => $filters,
            'canExport' => $this->canExport($request),
            ...$this->invoiceSummaryReport->catalogs($filters),
        ]);
    }

    public function exportInvoiceSummary(Request $request): BinaryFileResponse
    {
        abort_unless($this->canExport($request), 403);

        $filters = $this->invoiceSummaryReport->filtersFromRequest($request);
        $rows = $this->invoiceSummaryReport->groupedRows($filters);
        $totals = $this->invoiceSummaryReport->totals($rows);
        $filename = 'reporte-resumen-factura-'.$filters['year'].'.xlsx';

        return Excel::download(
            new InvoiceSummaryExport($rows, $filters, $totals),
            $filename,
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    public function sunatFixedAssets(Request $request): Response
    {
        $this->authorizeView($request);

        $filters = $this->sunatFixedAssetBookReport->filtersFromRequest($request);
        $result = $this->sunatFixedAssetBookReport->paginate($filters, $request);

        return Inertia::render('admin/reports/sunat-fixed-assets', [
            'rows' => $result['rows'],
            'totals' => $result['totals'],
            'warnings' => $result['warnings'],
            'pagination' => $result['pagination'],
            'filters' => $filters,
            'canExport' => $this->canExport($request),
            ...$this->sunatFixedAssetBookReport->catalogs($filters),
        ]);
    }

    public function exportSunatFixedAssets(Request $request): BinaryFileResponse
    {
        abort_unless($this->canExport($request), 403);

        $filters = $this->sunatFixedAssetBookReport->filtersFromRequest($request);
        $rows = $this->sunatFixedAssetBookReport->rows($filters);
        $filename = 'libro-activo-fijo-sunat-'.$filters['year'].'.xlsx';

        return Excel::download(
            new SunatFixedAssetBookExport($rows, $filters),
            $filename,
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    public function exportSunatFixedAssetsTxt(Request $request): HttpResponse
    {
        abort_unless($this->canExport($request), 403);

        $filters = $this->sunatFixedAssetBookReport->filtersFromRequest($request);
        abort_unless(strlen((string) $filters['ruc']) === 11, 422, 'Ingrese el RUC de 11 dígitos para generar el TXT.');

        $rows = $this->sunatFixedAssetBookReport->rows($filters);
        $filename = $this->sunatFixedAssetBookReport->txtFilename($filters, count($rows));

        return response($this->sunatFixedAssetBookReport->txtContent($rows), 200, [
            'Content-Type' => 'text/plain; charset=Windows-1252',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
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
