<?php

namespace App\Services;

use App\Models\Term;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Arsip satu periode kepengurusan: paket ZIP berisi berkas CSV (anggota, kegiatan, kehadiran, izin, denda, kas)
 * untuk diserahkan saat pergantian pengurus. Berjalan di queue tanpa user login, jadi semua kueri
 * dibatasi lewat term_id milik organisasi yang sama (global scope tidak aktif).
 */
class ArchiveService
{
    /** Tulis ZIP arsip ke $zipPath (disk lokal). Mengembalikan jumlah baris per berkas. */
    public function build(Term $term, string $zipPath): array
    {
        $dir = dirname($zipPath);
        $tmp = $dir.'/tmp-'.Str::random(10);
        if (! is_dir($tmp)) {
            mkdir($tmp, 0775, true);
        }
        $counts = [];
        try {
            foreach ($this->files($term) as $name => [$columns, $query]) {
                $counts[$name] = $this->writeCsv("$tmp/$name", $columns, $query);
            }
            $readme = "$tmp/BACA-SAYA.txt";
            file_put_contents($readme, $this->readme($term, $counts));

            $zip = new ZipArchive;
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Gagal membuat berkas ZIP.');
            }
            foreach (array_keys($counts) as $name) {
                $zip->addFile("$tmp/$name", $name);
            }
            $zip->addFile($readme, 'BACA-SAYA.txt');
            $zip->close();
        } finally {
            array_map('unlink', glob("$tmp/*") ?: []);
            @rmdir($tmp);
        }

        return $counts;
    }

    /** @return array<string, array{0: string[], 1: Builder}> */
    private function files(Term $term): array
    {
        $t = $term->id;

        return [
            'anggota.csv' => [
                ['no_anggota', 'nama', 'email', 'telepon', 'angkatan', 'divisi', 'jabatan', 'status_keanggotaan'],
                DB::table('memberships')->join('members', 'members.id', '=', 'memberships.member_id')
                    ->leftJoin('divisions', 'divisions.id', '=', 'memberships.division_id')->where('memberships.term_id', $t)
                    ->orderBy('members.member_no')
                    ->select('members.member_no', 'members.name', 'members.email', 'members.phone', 'members.cohort', 'divisions.name as division', 'memberships.role', 'memberships.status'),
            ],
            'kegiatan.csv' => [
                ['id', 'judul', 'tipe', 'divisi', 'mulai', 'selesai', 'check_in_buka', 'telat_setelah', 'check_in_tutup', 'wajib', 'ditutup'],
                DB::table('events')->leftJoin('divisions', 'divisions.id', '=', 'events.division_id')->where('events.term_id', $t)->orderBy('events.starts_at')
                    ->select('events.id', 'events.title', 'events.type', 'divisions.name as division', 'events.starts_at', 'events.ends_at', 'events.checkin_opens_at', 'events.late_after', 'events.checkin_closes_at', 'events.is_mandatory', 'events.closed_at'),
            ],
            'sesi.csv' => [
                ['id', 'kegiatan_id', 'judul', 'mulai', 'selesai'],
                DB::table('event_sessions')->join('events', 'events.id', '=', 'event_sessions.event_id')->where('events.term_id', $t)->orderBy('event_sessions.id')
                    ->select('event_sessions.id', 'event_sessions.event_id', 'event_sessions.title', 'event_sessions.starts_at', 'event_sessions.ends_at'),
            ],
            'kehadiran.csv' => [
                ['id', 'kegiatan_id', 'sesi_id', 'no_anggota', 'status', 'sumber', 'waktu_scan', 'perlu_ditinjau', 'alasan_tinjau', 'override', 'dibatalkan_pada'],
                DB::table('attendances')->join('events', 'events.id', '=', 'attendances.event_id')->join('members', 'members.id', '=', 'attendances.member_id')
                    ->where('events.term_id', $t)->orderBy('attendances.id')
                    ->select('attendances.id', 'attendances.event_id', 'attendances.session_id', 'members.member_no', 'attendances.status', 'attendances.source', 'attendances.scanned_at', 'attendances.needs_review', 'attendances.review_reason', 'attendances.override', 'attendances.voided_at'),
            ],
            'perubahan_kehadiran.csv' => [
                ['kehadiran_id', 'dari_status', 'ke_status', 'alasan', 'waktu'],
                DB::table('attendance_changes')->join('attendances', 'attendances.id', '=', 'attendance_changes.attendance_id')->join('events', 'events.id', '=', 'attendances.event_id')
                    ->where('events.term_id', $t)->orderBy('attendance_changes.id')
                    ->select('attendance_changes.attendance_id', 'attendance_changes.from_status', 'attendance_changes.to_status', 'attendance_changes.reason', 'attendance_changes.created_at'),
            ],
            'izin.csv' => [
                ['kegiatan_id', 'no_anggota', 'jenis', 'alasan', 'status', 'catatan_peninjau', 'ditinjau_pada'],
                DB::table('excuse_requests')->join('events', 'events.id', '=', 'excuse_requests.event_id')->join('members', 'members.id', '=', 'excuse_requests.member_id')
                    ->where('events.term_id', $t)->orderBy('excuse_requests.id')
                    ->select('excuse_requests.event_id', 'members.member_no', 'excuse_requests.type', 'excuse_requests.reason', 'excuse_requests.status', 'excuse_requests.review_note', 'excuse_requests.reviewed_at'),
            ],
            'denda.csv' => [
                ['kehadiran_id', 'no_anggota', 'jumlah_rp', 'status', 'catatan', 'ditangani_pada'],
                DB::table('fines')->join('members', 'members.id', '=', 'fines.member_id')->where('fines.term_id', $t)->orderBy('fines.id')
                    ->select('fines.attendance_id', 'members.member_no', 'fines.amount', 'fines.status', 'fines.note', 'fines.handled_at'),
            ],
            'kas.csv' => [
                ['tanggal', 'jenis', 'kategori', 'jumlah_rp', 'keterangan', 'dibatalkan_pada', 'alasan_batal'],
                DB::table('cash_entries')->join('cash_categories', 'cash_categories.id', '=', 'cash_entries.category_id')->where('cash_entries.term_id', $t)
                    ->orderBy('cash_entries.occurred_on')->orderBy('cash_entries.id')
                    ->select('cash_entries.occurred_on', 'cash_entries.kind', 'cash_categories.name as category', 'cash_entries.amount', 'cash_entries.description', 'cash_entries.voided_at', 'cash_entries.void_reason'),
            ],
        ];
    }

    private function writeCsv(string $path, array $columns, Builder $query): int
    {
        $h = fopen($path, 'w');
        fwrite($h, "\xEF\xBB\xBF"); // BOM agar Excel membaca UTF-8
        fputcsv($h, $columns, ',', '"', '');
        $n = 0;
        foreach ($query->cursor() as $row) {
            fputcsv($h, array_map([self::class, 'cell'], array_values((array) $row)), ',', '"', '');
            $n++;
        }
        fclose($h);

        return $n;
    }

    /** Sel CSV: boolean jadi 1/0, dan awalan rumus (= + - @) dinetralkan agar tidak dieksekusi spreadsheet. */
    public static function cell(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        $s = (string) ($v ?? '');

        return $s !== '' && str_contains("=+-@\t\r", $s[0]) && ! is_numeric($s) ? "'".$s : $s;
    }

    private function readme(Term $term, array $counts): string
    {
        $lines = ["Arsip periode {$term->name} ({$term->starts_on->toDateString()} s.d. {$term->ends_on->toDateString()})", 'Dibuat: '.now()->toDateTimeString(), '', 'Berkas dan jumlah baris:'];
        foreach ($counts as $name => $n) {
            $lines[] = "- $name: $n";
        }

        return implode("\n", [...$lines, '', 'Berkas ini berisi data pribadi anggota. Simpan di tempat aman dan hapus bila tidak lagi diperlukan.', 'Server menghapus unduhan ini otomatis setelah masa retensi ekspor.', '']);
    }
}
