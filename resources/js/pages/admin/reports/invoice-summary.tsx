import { Head, router } from '@inertiajs/react';
import { FileDown, LayoutGrid } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import type { DataTableColumn } from '@/components/data-table';
import { DataTable } from '@/components/data-table';
import { SearchFilter } from '@/components/search-filter';
import { TablePagination } from '@/components/table-pagination';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem, PaginationLink } from '@/types';

const MONTHS = ['01', '02', '03', '04', '05', '06', '07', '08', '09', '10', '11', '12'] as const;

type ReportRow = {
    id: string;
    gl_account: string;
    acquisition_date: string;
    invoice_number: string;
    supplier_ruc: string;
    supplier_name: string;
    description: string;
    condition: string;
    office: string;
    acquisition_amount: number;
    depreciation_rate: string;
    accumulated_previous: number;
    months: Record<string, number>;
    year_depreciation: number;
    accumulated_total: number;
    net_book_value: number;
    asset_count: number;
};

type Totals = {
    acquisition_amount: number;
    accumulated_previous: number;
    year_depreciation: number;
    accumulated_total: number;
    net_book_value: number;
    months: Record<string, number>;
    invoices: number;
    assets: number;
};

type Filters = {
    year: number;
    previous_year: number;
    q: string;
    zonal_id: string;
    office_id: string;
    category_id: string;
    include_minor: boolean;
    per_page: number;
    page: number;
};

type Option = { id: string; name: string; code?: string | null; zonal_id?: string };

type PageProps = {
    rows: ReportRow[];
    totals: Totals;
    pagination: {
        from: number | null;
        to: number | null;
        total: number;
        current_page: number;
        last_page: number;
        per_page: number;
        links: PaginationLink[];
    };
    filters: Filters;
    canExport: boolean;
    zonalsForFilter: Option[];
    officesForFilter: Option[];
    categoriesForFilter: Option[];
    yearsForFilter: number[];
    monthsForFilter: Record<string, string>;
    depreciationSummary: {
        approved_in_year: number;
        draft_in_year: number;
        approved_amount_in_year: number;
    };
};

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Alertas y reportes', href: '#' },
    { title: 'Reportes', href: '/admin/reports' },
    { title: 'Resumen por factura', href: '/admin/reports/invoice-summary' },
];

const SEARCH_DEBOUNCE_MS = 400;

function money(value: number | null): string {
    if (value == null) return '—';
    return new Intl.NumberFormat('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value);
}

function buildUrl(filters: Filters, page = 1): string {
    const search = new URLSearchParams();
    search.set('year', String(filters.year));
    if (filters.q) search.set('q', filters.q);
    if (filters.zonal_id) search.set('zonal_id', filters.zonal_id);
    if (filters.office_id) search.set('office_id', filters.office_id);
    if (filters.category_id) search.set('category_id', filters.category_id);
    if (filters.include_minor) search.set('include_minor', '1');
    search.set('per_page', String(filters.per_page));
    search.set('page', String(page));
    return `/admin/reports/invoice-summary?${search.toString()}`;
}

function buildExportUrl(filters: Filters): string {
    const search = new URLSearchParams();
    search.set('year', String(filters.year));
    if (filters.q) search.set('q', filters.q);
    if (filters.zonal_id) search.set('zonal_id', filters.zonal_id);
    if (filters.office_id) search.set('office_id', filters.office_id);
    if (filters.category_id) search.set('category_id', filters.category_id);
    if (filters.include_minor) search.set('include_minor', '1');
    return `/admin/reports/invoice-summary/export?${search.toString()}`;
}

export default function InvoiceSummaryReport({
    rows,
    totals,
    pagination,
    filters,
    canExport,
    zonalsForFilter,
    officesForFilter,
    categoriesForFilter,
    yearsForFilter,
    monthsForFilter,
    depreciationSummary,
}: PageProps) {
    const [searchInput, setSearchInput] = useState(filters.q ?? '');
    const officesFiltered = useMemo(
        () => (filters.zonal_id ? officesForFilter.filter((o) => o.zonal_id === filters.zonal_id) : officesForFilter),
        [filters.zonal_id, officesForFilter]
    );

    const applyFilters = (next: Partial<Filters> & { page?: number }) => {
        const merged = { ...filters, ...next };
        router.get(buildUrl(merged, next.page ?? 1), {}, { preserveState: true, preserveScroll: true });
    };

    useEffect(() => {
        setSearchInput(filters.q ?? '');
    }, [filters.q]);

    useEffect(() => {
        const pendingQ = searchInput.trim();
        if (pendingQ === (filters.q ?? '').trim()) {
            return;
        }
        const timer = window.setTimeout(() => {
            applyFilters({ q: pendingQ, page: 1 });
        }, SEARCH_DEBOUNCE_MS);
        return () => window.clearTimeout(timer);
    }, [searchInput, filters.q]);

    const columns: DataTableColumn<ReportRow>[] = [
        { key: 'gl_account', label: 'Cuenta contable', className: 'whitespace-nowrap' },
        { key: 'acquisition_date', label: 'Fecha de adq.', className: 'whitespace-nowrap' },
        { key: 'invoice_number', label: 'Factura #', className: 'whitespace-nowrap' },
        { key: 'supplier_ruc', label: 'RUC', className: 'whitespace-nowrap' },
        { key: 'supplier_name', label: 'Proveedor', className: 'whitespace-nowrap' },
        { key: 'description', label: 'Descripción', className: 'whitespace-nowrap' },
        { key: 'condition', label: 'Estado', className: 'whitespace-nowrap' },
        { key: 'office', label: 'EN CA', className: 'whitespace-nowrap' },
        {
            key: 'acquisition_amount',
            label: '(A) Valor histórico',
            className: 'whitespace-nowrap',
            render: (row) => money(row.acquisition_amount),
        },
        { key: 'depreciation_rate', label: 'Tasa', className: 'whitespace-nowrap' },
        {
            key: 'accumulated_previous',
            label: `Dep. acum. 31.12.${filters.previous_year}`,
            className: 'whitespace-nowrap',
            render: (row) => money(row.accumulated_previous),
        },
        ...MONTHS.map((month) => ({
            key: `month-${month}`,
            label: monthsForFilter[month] ?? month,
            className: 'whitespace-nowrap',
            render: (row: ReportRow) => money(row.months[month] ?? 0),
        })),
        {
            key: 'year_depreciation',
            label: `(B) Dep. ${filters.year}`,
            className: 'whitespace-nowrap',
            render: (row) => money(row.year_depreciation),
        },
        {
            key: 'accumulated_total',
            label: 'Total acum. + año',
            className: 'whitespace-nowrap',
            render: (row) => money(row.accumulated_total),
        },
        {
            key: 'net_book_value',
            label: `(A-B) Neto 31.12.${filters.year}`,
            className: 'whitespace-nowrap',
            render: (row) => money(row.net_book_value),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Resumen por factura" />

            <div className="flex flex-col gap-4 p-4 md:p-6">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="relative inline-block pb-1 text-xl font-semibold text-foreground">
                            Resumen por factura
                            <span className="absolute bottom-0 left-0 h-0.5 w-8 rounded-full bg-inv-primary" />
                        </h1>
                        <p className="text-muted-foreground mt-3 text-sm">
                            Año {filters.year}. Suma por factura para cruzar saldos con contabilidad. La depreciación sale de los movimientos aprobados.
                        </p>
                    </div>
                    {canExport && (
                        <a
                            href={buildExportUrl(filters)}
                            className="inline-flex size-10 shrink-0 cursor-pointer items-center justify-center rounded-md bg-[#217346] text-white shadow-sm hover:bg-[#1a5c38]"
                            aria-label="Exportar reporte a Excel"
                        >
                            <FileDown className="size-5" />
                        </a>
                    )}
                </div>

                <div className="rounded-xl border border-border bg-card p-3 shadow-sm">
                    <div className="flex flex-wrap items-center gap-2">
                        <Select
                            value={String(filters.year)}
                            onValueChange={(v) => applyFilters({ year: Number(v), page: 1 })}
                        >
                            <SelectTrigger className="h-9 w-[8.5rem]">
                                <SelectValue placeholder="Año" />
                            </SelectTrigger>
                            <SelectContent>
                                {yearsForFilter.map((year) => (
                                    <SelectItem key={year} value={String(year)}>
                                        Año {year}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <SearchFilter
                            value={searchInput}
                            onChange={setSearchInput}
                            placeholder="Buscar factura, RUC o código"
                            className="w-full sm:w-64"
                        />
                        <Select
                            value={filters.zonal_id === '' ? '_' : filters.zonal_id}
                            onValueChange={(v) => applyFilters({ zonal_id: v === '_' ? '' : v, office_id: '', page: 1 })}
                        >
                            <SelectTrigger className="h-9 w-[11.5rem]">
                                <SelectValue placeholder="Zonal" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="_">Todos los zonales</SelectItem>
                                {zonalsForFilter.map((z) => (
                                    <SelectItem key={z.id} value={z.id}>
                                        {z.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Select
                            value={filters.office_id === '' ? '_' : filters.office_id}
                            onValueChange={(v) => applyFilters({ office_id: v === '_' ? '' : v, page: 1 })}
                        >
                            <SelectTrigger className="h-9 w-[12rem]">
                                <SelectValue placeholder="Oficina" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="_">Todas las oficinas</SelectItem>
                                {officesFiltered.map((o) => (
                                    <SelectItem key={o.id} value={o.id}>
                                        {o.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Select
                            value={filters.category_id === '' ? '_' : filters.category_id}
                            onValueChange={(v) => applyFilters({ category_id: v === '_' ? '' : v, page: 1 })}
                        >
                            <SelectTrigger className="h-9 w-[13.5rem]">
                                <SelectValue placeholder="Categoría" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="_">{filters.include_minor ? 'Todas las categorías' : 'Todas las categorías A'}</SelectItem>
                                {categoriesForFilter.map((c) => (
                                    <SelectItem key={c.id} value={c.id}>
                                        {c.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Select
                            value={filters.include_minor ? '1' : '0'}
                            onValueChange={(v) => applyFilters({ include_minor: v === '1', category_id: '', page: 1 })}
                        >
                            <SelectTrigger className="h-9 w-[11.5rem]">
                                <SelectValue placeholder="Alcance" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="0">Solo categoría A</SelectItem>
                                <SelectItem value="1">Categoría A y B</SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                    <p className="text-muted-foreground mt-3 text-xs">
                        Cada fila suma los activos de la misma factura. (B) es la suma de ENE a DIC.
                        Movimientos aprobados del año: {depreciationSummary.approved_in_year} por {money(depreciationSummary.approved_amount_in_year)}.
                        {depreciationSummary.draft_in_year > 0
                            ? ` Hay ${depreciationSummary.draft_in_year} movimiento(s) en borrador; no entran al reporte hasta aprobarlos.`
                            : ''}
                    </p>
                </div>

                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <div className="rounded-xl border border-border bg-card p-3 shadow-sm">
                        <p className="text-muted-foreground text-xs">Facturas / activos</p>
                        <p className="mt-1 text-lg font-semibold">{totals.invoices} / {totals.assets}</p>
                    </div>
                    <div className="rounded-xl border border-border bg-card p-3 shadow-sm">
                        <p className="text-muted-foreground text-xs">(A) Valor histórico</p>
                        <p className="mt-1 text-lg font-semibold">{money(totals.acquisition_amount)}</p>
                    </div>
                    <div className="rounded-xl border border-border bg-card p-3 shadow-sm">
                        <p className="text-muted-foreground text-xs">(B) Depreciación {filters.year}</p>
                        <p className="mt-1 text-lg font-semibold">{money(totals.year_depreciation)}</p>
                    </div>
                    <div className="rounded-xl border border-border bg-card p-3 shadow-sm">
                        <p className="text-muted-foreground text-xs">(A-B) Activo neto</p>
                        <p className="mt-1 text-lg font-semibold">{money(totals.net_book_value)}</p>
                    </div>
                </div>

                <div className="rounded-xl border border-border bg-card shadow-sm">
                    <div className="flex items-center gap-2 px-3 pt-3 text-sm text-muted-foreground">
                        <LayoutGrid className="size-4" />
                        <span>{pagination.total} facturas</span>
                    </div>
                    <div className="overflow-x-auto p-3">
                        <DataTable
                            columns={columns}
                            data={rows}
                            keyExtractor={(row) => row.id}
                            emptyMessage="No hay facturas para este año."
                        />
                    </div>
                    <div className="px-3 py-3">
                        <TablePagination
                            from={pagination.from}
                            to={pagination.to}
                            total={pagination.total}
                            perPage={pagination.per_page}
                            currentPage={pagination.current_page}
                            lastPage={pagination.last_page}
                            links={pagination.links}
                            buildPageUrl={(page) => buildUrl(filters, page)}
                            onPerPageChange={(perPage) => applyFilters({ per_page: perPage, page: 1 })}
                            perPageOptions={[25, 50, 100]}
                        />
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
