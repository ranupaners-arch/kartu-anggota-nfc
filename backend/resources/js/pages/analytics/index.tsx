import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import AppLayout from '@/layouts/app-layout';

type Rate = { label: string; total: number; present: number; rate: number | null };
type TermRate = { id: number; name: string; total: number; present: number; rate: number | null };
type Arrival = { label: string; count: number };

interface Props {
    terms: { id: number; name: string }[]; term: { id: number; name: string } | null;
    termTrend: TermRate[]; cohorts: Rate[]; eventTypes: Rate[]; arrivals: Arrival[];
}

const pct = (v: number | null) => (v === null ? '-' : `${Number(v).toLocaleString('id-ID', { maximumFractionDigits: 1 })}%`);

/** Daftar batang horizontal: label, batang sebanding nilai, angka di kanan. */
function Bars({ rows, empty }: { rows: { label: string; value: number | null; text: string; hint?: string }[]; empty: string }) {
    if (rows.length === 0) return <p className="text-sm text-muted-foreground">{empty}</p>;
    const max = Math.max(...rows.map((r) => r.value ?? 0), 1);
    return (
        <ul className="grid gap-2 text-sm">
            {rows.map((r) => (
                <li key={r.label} className="grid grid-cols-[minmax(6rem,10rem)_1fr_auto] items-center gap-3">
                    <span className="truncate" title={r.label}>{r.label}</span>
                    <span className="h-2 rounded-full bg-muted" aria-hidden>
                        <span className="block h-2 rounded-full bg-primary" style={{ width: `${((r.value ?? 0) / max) * 100}%` }} />
                    </span>
                    <span className="tabular-nums">{r.text}{r.hint && <span className="ml-2 text-xs text-muted-foreground">{r.hint}</span>}</span>
                </li>
            ))}
        </ul>
    );
}

const rateRows = (rows: Rate[]) => rows.map((r) => ({ label: r.label, value: r.rate, text: pct(r.rate), hint: `${r.present}/${r.total}` }));

export default function Analytics({ terms, term, termTrend, cohorts, eventTypes, arrivals }: Props) {
    const [termId, setTermId] = useState(String(term?.id ?? ''));
    const arrivalTotal = arrivals.reduce((n, a) => n + a.count, 0);

    return (
        <AppLayout title="Analitik">
            <Head title="Analitik" />
            <div className="flex flex-wrap items-center gap-2">
                <NativeSelect value={termId} aria-label="Periode" onChange={(e) => { setTermId(e.target.value); router.get('/analitik', { term_id: e.target.value }, { preserveState: true }); }}>
                    {terms.map((t) => <NativeSelectOption key={t.id} value={t.id}>{t.name}</NativeSelectOption>)}
                </NativeSelect>
                <p className="text-sm text-muted-foreground">Persentase hadir = (hadir + telat) dari seluruh catatan kehadiran.</p>
            </div>
            <div className="grid gap-4 lg:grid-cols-2">
                <Card className="lg:col-span-2">
                    <CardHeader><CardTitle>Tren antarperiode</CardTitle><CardDescription>Persentase hadir pada 8 periode terakhir.</CardDescription></CardHeader>
                    <CardContent><Bars empty="Belum ada data kehadiran." rows={termTrend.map((t) => ({ label: t.name, value: t.rate, text: pct(t.rate), hint: `${t.present}/${t.total}` }))} /></CardContent>
                </Card>
                <Card>
                    <CardHeader><CardTitle>Per angkatan</CardTitle><CardDescription>{term?.name}. Terendah di atas.</CardDescription></CardHeader>
                    <CardContent><Bars empty="Belum ada data di periode ini." rows={rateRows(cohorts)} /></CardContent>
                </Card>
                <Card>
                    <CardHeader><CardTitle>Per tipe kegiatan</CardTitle><CardDescription>{term?.name}. Terendah di atas.</CardDescription></CardHeader>
                    <CardContent><Bars empty="Belum ada data di periode ini." rows={rateRows(eventTypes)} /></CardContent>
                </Card>
                <Card className="lg:col-span-2">
                    <CardHeader><CardTitle>Jam kedatangan</CardTitle><CardDescription>Waktu scan yang hadir atau telat, terhadap jam mulai sesi ({term?.name}).</CardDescription></CardHeader>
                    <CardContent>
                        <Bars empty="Belum ada scan di periode ini." rows={arrivalTotal === 0 ? [] : arrivals.map((a) => ({ label: a.label, value: a.count, text: String(a.count), hint: pct((a.count / arrivalTotal) * 100) }))} />
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
