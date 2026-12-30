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

type ReportRow = {
    id: string;
    punto_venta: string;
    cod_inventario: string;
    ruc_proveedor: string;
    razon_social: string;
    factura: string;
    fecha_adquisicion: string;
    tipo_bien: string;
    subcategoria: string;
    descripcion: string;
    modelo_marca_serie: string;
    estado_bien: string;
    condicion_bien: string;
    almacen_bien: string;
    activo_adquisicion: number | null;
    activo_neto: number | null;
    depreciacion_inicio_mes: number | null;
    depreciacion_mes: number | null;
    depreciacion_acumulada: number | null;
};

type Filters = {
    period_from: string;
    period_to: string;
    year_from: number;
    month_from: number;
    year_to: number;
    month_to: number;
    cutoff_date: string;
    period_start_date: string;
    period_end_date: string;
    is_range: boolean;
    q: string;
    zonal_id: string;
    office_id: string;
    category_id: string;
    include_minor: boolean;
    per_page: number;
};

type Option = { id: string; name: string; code?: string | null; zonal_id?: string };
type MonthOption = { value: number; label: string };

type PageProps = {
    rows: ReportRow[];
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
    monthsForFilter: MonthOption[];
    depreciationSummary: {
        approved_in_range: number;
        draft_in_range: number;
        approved_amount_in_range: number;
    };
};

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Alertas y reportes', href: '#' },
    { title: 'Reportes', href: '/admin/reports' },
    { title: 'Activos fijos detallado', href: '/admin/reports/fixed-assets-detail' },
];

const SEARCH_DEBOUNCE_MS = 400;

function money(value: number | null): string {
    if (value == null) return '—';
    return new Intl.NumberFormat('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value);
}

function toPeriod(year: number, month: number): string {
    return `${year}-${String(month).padStart(2, '0')}`;
}

function formatDate(value: string): string {
    return value.split('-').reverse().join('/');
}

function buildUrl(filters: Filters, page = 1): string {
    const search = new URLSearchParams();
    search.set('period_from', filters.period_from);
    search.set('period_to', filters.period_to);
    if (filters.q) search.set('q', filters.q);
    if (filters.zonal_id) search.set('zonal_id', filters.zonal_id);
    if (filters.office_id) search.set('office_id', filters.office_id);
    if (filters.category_id) search.set('category_id', filters.category_id);
    if (filters.include_minor) search.set('include_minor', '1');
    search.set('per_page', String(filters.per_page));
    search.set('page', String(page));
    return `/admin/reports/fixed-assets-detail?${search.toString()}`;
}

function buildExportUrl(filters: Filters): string {
    const search = new URLSearchParams();
    search.set('period_from', filters.period_from);
    search.set('period_to', filters.period_to);
    if (filters.q) search.set('q', filters.q);
    if (filters.zonal_id) search.set('zonal_id', filters.zonal_id);
    if (filters.office_id) search.set('office_id', filters.office_id);
    if (filters.category_id) search.set('category_id', filters.category_id);
    if (filters.include_minor) search.set('include_minor', '1');
    return `/admin/reports/fixed-assets-detail/export?${search.toString()}`;
}

export default function FixedAssetsDetailReport({
    rows,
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
        const periodFrom = next.period_from ?? toPeriod(merged.year_from, merged.month_from);
        const periodTo = next.period_to ?? toPeriod(merged.year_to, merged.month_to);
        router.get(
            buildUrl({ ...merged, period_from: periodFrom, period_to: periodTo }, next.page ?? 1),
            {},
            { preserveState: true, preserveScroll: true }
        );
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

    const startLabel = formatDate(filters.period_start_date);
    const endLabel = formatDate(filters.period_end_date);
    const depPeriodLabel = filters.is_range ? '(D) Dep. periodo' : '(D) Dep. mes';

    const columns: DataTableColumn<ReportRow>[] = [
        { key: 'punto_venta', label: 'Punto de venta', className: 'whitespace-nowrap' },
        { key: 'cod_inventario', label: 'Cód. inventario', className: 'whitespace-nowrap' },
        { key: 'ruc_proveedor', label: 'RUC', className: 'whitespace-nowrap' },
        { key: 'razon_social', label: 'Razón social', className: 'whitespace-nowrap' },
        { key: 'factura', label: 'Factura', className: 'whitespace-nowrap' },
        { key: 'fecha_adquisicion', label: 'F. adquisición', className: 'whitespace-nowrap' },
        { key: 'tipo_bien', label: 'Tipo bien', className: 'whitespace-nowrap' },
        { key: 'descripcion', label: 'Descripción', className: 'whitespace-nowrap' },
        { key: 'modelo_marca_serie', label: 'Modelo - Marca - Serie', className: 'whitespace-nowrap' },
        { key: 'estado_bien', label: 'Estado', className: 'whitespace-nowrap' },
        { key: 'condicion_bien', label: 'Condición', className: 'whitespace-nowrap' },
        { key: 'almacen_bien', label: 'Almacén', className: 'whitespace-nowrap' },
        {
            key: 'activo_adquisicion',
            label: '(A) Adquisición',
            className: 'whitespace-nowrap',
            render: (row) => money(row.activo_adquisicion),
        },
        {
            key: 'activo_neto',
            label: '(B) Neto',
            className: 'whitespace-nowrap',
            render: (row) => money(row.activo_neto),
        },
        {
            key: 'depreciacion_inicio_mes',
            label: `C al ${startLabel}`,
            className: 'whitespace-nowrap',
            render: (row) => money(row.depreciacion_inicio_mes),
        },
        {
            key: 'depreciacion_mes',
            label: depPeriodLabel,
            className: 'whitespace-nowrap',
            render: (row) => money(row.depreciacion_mes),
        },
        {
            key: 'depreciacion_acumulada',
            label: `E al ${endLabel}`,
            className: 'whitespace-nowrap',
            render: (row) => money(row.depreciacion_acumulada),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Activos fijos detallado" />

            <div className="flex flex-col gap-4 p-4 md:p-6">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="relative inline-block pb-1 text-xl font-semibold text-foreground">
                            Activos fijos detallado
                            <span className="absolute bottom-0 left-0 h-0.5 w-8 rounded-full bg-inv-primary" />
                        </h1>
                        <p className="text-muted-foreground mt-3 text-sm">
                            Periodo del {startLabel} al {endLabel}. C, D y E salen de la depreciación aprobada.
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
                            value={String(filters.year_from)}
                            onValueChange={(v) => applyFilters({ year_from: Number(v), period_from: toPeriod(Number(v), filters.month_from), page: 1 })}
                        >
                            <SelectTrigger className="h-9 w-[8.5rem]">
                                <SelectValue placeholder="Año desde" />
                            </SelectTrigger>
                            <SelectContent>
                                {yearsForFilter.map((year) => (
                                    <SelectItem key={`from-${year}`} value={String(year)}>
                                        Desde {year}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Select
                            value={String(filters.month_from)}
                            onValueChange={(v) => applyFilters({ month_from: Number(v), period_from: toPeriod(filters.year_from, Number(v)), page: 1 })}
                        >
                            <SelectTrigger className="h-9 w-[9.25rem]">
                                <SelectValue placeholder="Mes desde" />
                            </SelectTrigger>
                            <SelectContent>
                                {monthsForFilter.map((month) => (
                                    <SelectItem key={`from-m-${month.value}`} value={String(month.value)}>
                                        {month.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Select
                            value={String(filters.year_to)}
                            onValueChange={(v) => applyFilters({ year_to: Number(v), period_to: toPeriod(Number(v), filters.month_to), page: 1 })}
                        >
                            <SelectTrigger className="h-9 w-[8.5rem]">
                                <SelectValue placeholder="Año hasta" />
                            </SelectTrigger>
                            <SelectContent>
                                {yearsForFilter.map((year) => (
                                    <SelectItem key={`to-${year}`} value={String(year)}>
                                        Hasta {year}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Select
                            value={String(filters.month_to)}
                            onValueChange={(v) => applyFilters({ month_to: Number(v), period_to: toPeriod(filters.year_to, Number(v)), page: 1 })}
                        >
                            <SelectTrigger className="h-9 w-[9.25rem]">
                                <SelectValue placeholder="Mes hasta" />
                            </SelectTrigger>
                            <SelectContent>
                                {monthsForFilter.map((month) => (
                                    <SelectItem key={`to-m-${month.value}`} value={String(month.value)}>
                                        {month.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <SearchFilter
                            value={searchInput}
                            onChange={setSearchInput}
                            placeholder="Buscar código, serie o modelo"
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
                        Un mismo mes en desde y hasta cierra ese mes. Un rango suma la depreciación aprobada de todos los meses incluidos.
                        Movimientos aprobados del periodo: {depreciationSummary.approved_in_range} por {money(depreciationSummary.approved_amount_in_range)}.
                        {depreciationSummary.draft_in_range > 0
                            ? ` Hay ${depreciationSummary.draft_in_range} movimiento(s) en borrador; no entran al reporte hasta aprobarlos.`
                            : ''}
                    </p>
                </div>

                <div className="rounded-xl border border-border bg-card shadow-sm">
                    <div className="flex items-center gap-2 px-3 pt-3 text-sm text-muted-foreground">
                        <LayoutGrid className="size-4" />
                        <span>{pagination.total} registros</span>
                    </div>
                    <div className="overflow-x-auto p-3">
                        <DataTable
                            columns={columns}
                            data={rows}
                            keyExtractor={(row) => row.id}
                            emptyMessage="No hay activos para este periodo."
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
