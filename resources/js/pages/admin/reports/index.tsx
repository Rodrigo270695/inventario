import { Head, Link } from '@inertiajs/react';
import { FileSpreadsheet, FileText, TableProperties } from 'lucide-react';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';

type ReportsIndexProps = {
    canExport: boolean;
};

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Alertas y reportes', href: '#' },
    { title: 'Reportes', href: '/admin/reports' },
];

const REPORTS = [
    {
        title: 'Activos fijos detallado',
        description: 'Reporte por unidad: PDV, código, factura, valores y depreciación aprobada por año y mes.',
        href: '/admin/reports/fixed-assets-detail',
        icon: TableProperties,
        ready: true,
    },
    {
        title: 'Resumen por factura',
        description: 'Cruce de saldos con contabilidad, agrupado por factura y depreciación mensual.',
        href: '/admin/reports/invoice-summary',
        icon: FileSpreadsheet,
        ready: true,
    },
    {
        title: 'Libro Activo Fijo SUNAT',
        description: 'Estructura PLE en Excel y TXT para el libro de activos fijos.',
        href: '/admin/reports/sunat-fixed-assets',
        icon: FileText,
        ready: true,
    },
];

export default function ReportsIndex({ canExport }: ReportsIndexProps) {
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Reportes" />

            <div className="flex flex-col gap-4 p-4 md:p-6">
                <div>
                    <h1 className="relative inline-block pb-1 text-xl font-semibold text-foreground">
                        Reportes
                        <span className="absolute bottom-0 left-0 h-0.5 w-8 rounded-full bg-inv-primary" />
                    </h1>
                    <p className="text-muted-foreground mt-3 text-sm">
                        Reportes de activos fijos para inventario, contabilidad y SUNAT.
                        {canExport ? ' Puede exportar los reportes disponibles a Excel.' : ''}
                    </p>
                </div>

                <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    {REPORTS.map((report) => {
                        const Icon = report.icon;
                        const content = (
                            <div className="flex h-full flex-col gap-3 rounded-xl border border-border bg-card p-4 shadow-sm">
                                <div className="flex items-start justify-between gap-3">
                                    <div className="flex size-10 items-center justify-center rounded-lg bg-inv-primary/10 text-inv-primary">
                                        <Icon className="size-5" />
                                    </div>
                                    <span
                                        className={
                                            report.ready
                                                ? 'rounded-full bg-emerald-100 px-2 py-0.5 text-[11px] font-medium text-emerald-800'
                                                : 'rounded-full bg-muted px-2 py-0.5 text-[11px] font-medium text-muted-foreground'
                                        }
                                    >
                                        {report.ready ? 'Disponible' : 'Próximamente'}
                                    </span>
                                </div>
                                <div>
                                    <h2 className="font-semibold text-foreground">{report.title}</h2>
                                    <p className="text-muted-foreground mt-1 text-sm">{report.description}</p>
                                </div>
                            </div>
                        );

                        if (!report.ready) {
                            return (
                                <div key={report.title} className="opacity-70">
                                    {content}
                                </div>
                            );
                        }

                        return (
                            <Link key={report.title} href={report.href} className="block transition hover:-translate-y-0.5">
                                {content}
                            </Link>
                        );
                    })}
                </div>
            </div>
        </AppLayout>
    );
}
