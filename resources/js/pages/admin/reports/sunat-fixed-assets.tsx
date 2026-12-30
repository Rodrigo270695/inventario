import { Head, router } from '@inertiajs/react';
import { FileDown, FileText, LayoutGrid } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import type { DataTableColumn } from '@/components/data-table';
import { DataTable } from '@/components/data-table';
import { SearchFilter } from '@/components/search-filter';
import { TablePagination } from '@/components/table-pagination';
import { Input } from '@/components/ui/input';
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
    code: string;
    periodo: string;
    cuo: string;
    correlativo_asiento: string;
    codigo_propio: string;
    cuenta_contable: string;
    estado_activo: string;
    descripcion: string;
    marca: string;
    modelo: string;
    serie: string;
    saldo_inicial: string;
    adquisiciones: string;
    retiros: string;
    fecha_adquisicion: string;
    porcentaje_depreciacion: string;
    depreciacion_acumulada_anterior: string;
    depreciacion_ejercicio: string;
    estado_operacion: string;
    warnings: string[];
};

type Totals = {
    assets: number;
    saldo_inicial: number;
    adquisiciones: number;
    retiros: number;
    depreciacion_acumulada_anterior: number;
    depreciacion_ejercicio: number;
};

type Filters = {
    year: number;
    previous_year: number;
    period: string;
    ruc: string;
    q: string;
    zonal_id: string;
    office_id: string;
    category_id: string;
    per_page: number;
    page: number;
};

type Option = { id: string; name: string; code?: string | null; zonal_id?: string };

type PageProps = {
    rows: ReportRow[];
    totals: Totals;
    warnings: string[];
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
    depreciationSummary: {
        approved_in_year: number;
        draft_in_year: number;
        approved_amount_in_year: number;
    };
};

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Alertas y reportes', href: '#' },
    { title: 'Reportes', href: '/admin/reports' },
    { title: 'Libro Activo Fijo SUNAT', href: '/admin/reports/sunat-fixed-assets' },
];

const SEARCH_DEBOUNCE_MS = 400;

function money(value: number | string | null): string {
    if (value == null || value === '') return '—';
    return new Intl.NumberFormat('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value));
}

function buildQuery(filters: Filters, page?: number): URLSearchParams {
    const search = new URLSearchParams();
    search.set('year', String(filters.year));
    if (filters.ruc) search.set('ruc', filters.ruc);
    if (filters.q) search.set('q', filters.q);
    if (filters.zonal_id) search.set('zonal_id', filters.zonal_id);
    if (filters.office_id) search.set('office_id', filters.office_id);
    if (filters.category_id) search.set('category_id', filters.category_id);
    search.set('per_page', String(filters.per_page));
    if (page) search.set('page', String(page));
    return search;
}

function buildUrl(filters: Filters, page = 1): string {
    return `/admin/reports/sunat-fixed-assets?${buildQuery(filters, page).toString()}`;
}

function buildExportUrl(filters: Filters, format: 'xlsx' | 'txt'): string {
    const path = format === 'txt' ? '/admin/reports/sunat-fixed-assets/export-txt' : '/admin/reports/sunat-fixed-assets/export';
    return `${path}?${buildQuery(filters).toString()}`;
}

export default function SunatFixedAssetsReport({
    rows,
    totals,
    warnings,
    pagination,
    filters,
    canExport,
    zonalsForFilter,
    officesForFilter,
    categoriesForFilter,
    yearsForFilter,
    depreciationSummary,
}: PageProps) {
    const [searchInput, setSearchInput] = useState(filters.q ?? '');
    const [rucInput, setRucInput] = useState(filters.ruc ?? '');
    const officesFiltered = useMemo(
        () => (filters.zonal_id ? officesForFilter.filter((o) => o.zonal_id === filters.zonal_id) : officesForFilter),
        [filters.zonal_id, officesForFilter]
    );
    const rucReady = rucInput.replace(/\D/g, '').length === 11;

    const applyFilters = (next: Partial<Filters> & { page?: number }) => {
        const merged = { ...filters, ruc: rucInput.replace(/\D/g, ''), ...next };
        router.get(buildUrl(merged, next.page ?? 1), {}, { preserveState: true, preserveScroll: true });
    };

    useEffect(() => {
        setSearchInput(filters.q ?? '');
        setRucInput(filters.ruc ?? '');
    }, [filters.q, filters.ruc]);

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
        { key: 'code', label: 'Código', className: 'whitespace-nowrap' },
        { key: 'periodo', label: 'Periodo', className: 'whitespace-nowrap' },
        { key: 'cuo', label: 'CUO', className: 'whitespace-nowrap' },
        { key: 'correlativo_asiento', label: 'Asiento', className: 'whitespace-nowrap' },
        { key: 'cuenta_contable', label: 'Cuenta', className: 'whitespace-nowrap' },
        { key: 'estado_activo', label: 'Estado', className: 'whitespace-nowrap' },
        { key: 'descripcion', label: 'Descripción', className: 'whitespace-nowrap' },
        { key: 'marca', label: 'Marca', className: 'whitespace-nowrap' },
        { key: 'modelo', label: 'Modelo', className: 'whitespace-nowrap' },
        { key: 'serie', label: 'Serie', className: 'whitespace-nowrap' },
        { key: 'fecha_adquisicion', label: 'F. adquisición', className: 'whitespace-nowrap' },
        {
            key: 'saldo_inicial',
            label: 'Saldo inicial',
            className: 'whitespace-nowrap',
            render: (row) => money(row.saldo_inicial),
        },
        {
            key: 'adquisiciones',
            label: 'Adquisiciones',
            className: 'whitespace-nowrap',
            render: (row) => money(row.adquisiciones),
        },
        {
            key: 'retiros',
            label: 'Retiros',
            className: 'whitespace-nowrap',
            render: (row) => money(row.retiros),
        },
        { key: 'porcentaje_depreciacion', label: 'Tasa', className: 'whitespace-nowrap' },
        {
            key: 'depreciacion_acumulada_anterior',
            label: `Dep. acum. ${filters.previous_year}`,
            className: 'whitespace-nowrap',
            render: (row) => money(row.depreciacion_acumulada_anterior),
        },
        {
            key: 'depreciacion_ejercicio',
            label: `Dep. ${filters.year}`,
            className: 'whitespace-nowrap',
            render: (row) => money(row.depreciacion_ejercicio),
        },
        { key: 'estado_operacion', label: 'Est. op.', className: 'whitespace-nowrap' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Libro Activo Fijo SUNAT" />

            <div className="flex flex-col gap-4 p-4 md:p-6">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="relative inline-block pb-1 text-xl font-semibold text-foreground">
                            Libro Activo Fijo SUNAT
                            <span className="absolute bottom-0 left-0 h-0.5 w-8 rounded-full bg-inv-primary" />
                        </h1>
                        <p className="text-muted-foreground mt-3 text-sm">
                            PLE 7.1 del año {filters.year}. Periodo {filters.period}. Solo categoría A. La depreciación sale de los movimientos aprobados.
                        </p>
                    </div>
                    {canExport && (
                        <div className="flex items-center gap-2">
                            <a
                                href={buildExportUrl({ ...filters, ruc: rucInput.replace(/\D/g, '') }, 'xlsx')}
                                className="inline-flex size-10 shrink-0 cursor-pointer items-center justify-center rounded-md bg-[#217346] text-white shadow-sm hover:bg-[#1a5c38]"
                                aria-label="Exportar libro a Excel"
                            >
                                <FileDown className="size-5" />
                            </a>
                            <a
                                href={rucReady ? buildExportUrl({ ...filters, ruc: rucInput.replace(/\D/g, '') }, 'txt') : undefined}
                                className={`inline-flex size-10 shrink-0 items-center justify-center rounded-md text-white shadow-sm ${
                                    rucReady ? 'cursor-pointer bg-[#1d4f91] hover:bg-[#163d70]' : 'cursor-not-allowed bg-muted text-muted-foreground'
                                }`}
                                aria-label="Exportar libro a TXT"
                                onClick={(e) => {
                                    if (!rucReady) e.preventDefault();
                                }}
                            >
                                <FileText className="size-5" />
                            </a>
                        </div>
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
                        <Input
                            value={rucInput}
                            onChange={(e) => setRucInput(e.target.value.replace(/\D/g, '').slice(0, 11))}
                            onBlur={() => {
                                const nextRuc = rucInput.replace(/\D/g, '');
                                if (nextRuc !== (filters.ruc ?? '')) {
                                    applyFilters({ ruc: nextRuc, page: 1 });
                                }
                            }}
                            placeholder="RUC 11 dígitos"
                            className="h-9 w-[10.5rem]"
                            inputMode="numeric"
                        />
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
                                <SelectItem value="_">Todas las categorías A</SelectItem>
                                {categoriesForFilter.map((c) => (
                                    <SelectItem key={c.id} value={c.id}>
                                        {c.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <p className="text-muted-foreground mt-3 text-xs">
                        El Excel sirve para revisar. El TXT sale con nombre oficial LE + RUC + año + 070100 y campos separados por palote.
                        Movimientos aprobados del año: {depreciationSummary.approved_in_year} por {money(depreciationSummary.approved_amount_in_year)}.
                        {depreciationSummary.draft_in_year > 0
                            ? ` Hay ${depreciationSummary.draft_in_year} movimiento(s) en borrador; no entran al libro hasta aprobarlos.`
                            : ''}
                    </p>
                    {warnings.length > 0 && (
                        <ul className="text-muted-foreground mt-2 list-disc space-y-1 pl-4 text-xs">
                            {warnings.map((warning) => (
                                <li key={warning}>{warning}</li>
                            ))}
                        </ul>
                    )}
                </div>

                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <div className="rounded-xl border border-border bg-card p-3 shadow-sm">
                        <p className="text-muted-foreground text-xs">Activos</p>
                        <p className="mt-1 text-lg font-semibold">{totals.assets}</p>
                    </div>
                    <div className="rounded-xl border border-border bg-card p-3 shadow-sm">
                        <p className="text-muted-foreground text-xs">Saldo inicial + adquisiciones</p>
                        <p className="mt-1 text-lg font-semibold">{money(totals.saldo_inicial + totals.adquisiciones)}</p>
                    </div>
                    <div className="rounded-xl border border-border bg-card p-3 shadow-sm">
                        <p className="text-muted-foreground text-xs">Depreciación {filters.year}</p>
                        <p className="mt-1 text-lg font-semibold">{money(totals.depreciacion_ejercicio)}</p>
                    </div>
                    <div className="rounded-xl border border-border bg-card p-3 shadow-sm">
                        <p className="text-muted-foreground text-xs">Retiros</p>
                        <p className="mt-1 text-lg font-semibold">{money(totals.retiros)}</p>
                    </div>
                </div>

                <div className="rounded-xl border border-border bg-card shadow-sm">
                    <div className="flex items-center gap-2 px-3 pt-3 text-sm text-muted-foreground">
                        <LayoutGrid className="size-4" />
                        <span>{pagination.total} activos</span>
                    </div>
                    <div className="overflow-x-auto p-3">
                        <DataTable
                            columns={columns}
                            data={rows}
                            keyExtractor={(row) => row.id}
                            emptyMessage="No hay activos fijos para este año."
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
