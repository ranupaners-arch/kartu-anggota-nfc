<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceChange;
use App\Models\CashCategory;
use App\Models\CashEntry;
use App\Models\Division;
use App\Models\Event;
use App\Models\ExcuseRequest;
use App\Models\Export;
use App\Models\Fine;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Term;
use App\Models\User;
use App\Services\ArchiveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/** Arsip periode: ZIP berisi CSV seluruh data satu periode, terisolasi per organisasi. */
class ArchiveTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Term $term;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->org = Organization::create(['name' => 'HMPS', 'slug' => 'hmps']);
        $this->term = Term::create(['organization_id' => $this->org->id, 'name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'is_current' => true]);
        $this->admin = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'super_admin']);
    }

    /** Data lengkap satu anggota di organisasi/periode tertentu. */
    private function seedTermData(Organization $org, Term $term, string $no, string $name): void
    {
        $division = Division::create(['organization_id' => $org->id, 'name' => "Humas $no"]);
        $m = Member::create(['organization_id' => $org->id, 'member_no' => $no, 'name' => $name, 'cohort' => '2024']);
        Membership::create(['member_id' => $m->id, 'term_id' => $term->id, 'division_id' => $division->id, 'status' => 'active']);
        $s = now();
        $e = Event::create(['organization_id' => $org->id, 'term_id' => $term->id, 'title' => "Rapat $no", 'starts_at' => $s, 'ends_at' => $s->copy()->addHour(),
            'checkin_opens_at' => $s->copy()->subMinutes(30), 'late_after' => $s->copy()->addMinutes(10), 'checkin_closes_at' => $s->copy()->addHour()]);
        $a = Attendance::create(['event_id' => $e->id, 'session_id' => $e->defaultSession()->id, 'member_id' => $m->id, 'status' => 'alpa']);
        AttendanceChange::create(['attendance_id' => $a->id, 'from_status' => 'alpa', 'to_status' => 'izin', 'reason' => "Koreksi $no"]);
        ExcuseRequest::create(['event_id' => $e->id, 'member_id' => $m->id, 'type' => 'sakit', 'reason' => "Demam $no"]);
        Fine::create(['member_id' => $m->id, 'attendance_id' => $a->id, 'term_id' => $term->id, 'amount' => 5000]);
        $cat = CashCategory::create(['organization_id' => $org->id, 'kind' => 'in', 'name' => "Kas $no"]);
        CashEntry::create(['organization_id' => $org->id, 'term_id' => $term->id, 'category_id' => $cat->id, 'kind' => 'in', 'amount' => 10000, 'occurred_on' => '2026-03-01', 'description' => "Setoran $no"]);
    }

    /** @return array<string,string> isi tiap berkas dalam ZIP */
    private function unzip(Export $export): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export->path)) === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();

        return $files;
    }

    public function test_super_admin_gets_zip_with_all_term_data_and_nothing_from_other_orgs(): void
    {
        $this->seedTermData($this->org, $this->term, 'A1', 'Ani');
        $other = Organization::create(['name' => 'Lain', 'slug' => 'lain']);
        $otherTerm = Term::create(['organization_id' => $other->id, 'name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'is_current' => true]);
        $this->seedTermData($other, $otherTerm, 'Z9', 'Zaki');
        $oldTerm = Term::create(['organization_id' => $this->org->id, 'name' => '2025', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'is_current' => false]);
        $this->seedTermData($this->org, $oldTerm, 'O5', 'Oki');

        $this->actingAs($this->admin)->post('/rekap/arsip', ['term_id' => $this->term->id])->assertRedirect()->assertSessionHasNoErrors();

        $export = Export::firstOrFail();
        $this->assertSame(['archive', 'zip', 'ready'], [$export->report, $export->format, $export->status], (string) $export->error);
        $files = $this->unzip($export);
        $this->assertEqualsCanonicalizing(
            ['anggota.csv', 'kegiatan.csv', 'sesi.csv', 'kehadiran.csv', 'perubahan_kehadiran.csv', 'izin.csv', 'denda.csv', 'kas.csv', 'BACA-SAYA.txt'],
            array_keys($files),
        );
        foreach (['anggota.csv' => 'Ani', 'kegiatan.csv' => 'Rapat A1', 'kehadiran.csv' => 'A1', 'perubahan_kehadiran.csv' => 'Koreksi A1', 'izin.csv' => 'Demam A1', 'denda.csv' => '5000', 'kas.csv' => 'Setoran A1'] as $file => $needle) {
            $this->assertStringContainsString($needle, $files[$file], $file);
        }
        $all = implode("\n", $files);
        $this->assertStringNotContainsString('Z9', $all);
        $this->assertStringNotContainsString('Zaki', $all);
        $this->assertStringNotContainsString('O5', $all);
        $this->assertStringContainsString('anggota.csv: 1', $files['BACA-SAYA.txt']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'export.requested', 'entity_id' => $export->id]);
    }

    public function test_download_is_available_to_requester_only_among_admins(): void
    {
        $this->seedTermData($this->org, $this->term, 'A1', 'Ani');
        $this->actingAs($this->admin)->post('/rekap/arsip', ['term_id' => $this->term->id]);
        $export = Export::firstOrFail();

        $this->actingAs($this->admin)->get("/ekspor/{$export->id}/unduh")->assertOk()->assertDownload();
        $divAdmin = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'division_admin']);
        $this->actingAs($divAdmin)->get("/ekspor/{$export->id}/unduh")->assertForbidden();
    }

    public function test_only_super_admin_can_request_an_archive(): void
    {
        $divAdmin = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'division_admin']);

        $this->actingAs($divAdmin)->post('/rekap/arsip', ['term_id' => $this->term->id])->assertForbidden();
        $this->assertDatabaseCount('exports', 0);
    }

    public function test_cannot_archive_a_term_of_another_organization(): void
    {
        $other = Organization::create(['name' => 'Lain', 'slug' => 'lain']);
        $otherTerm = Term::create(['organization_id' => $other->id, 'name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'is_current' => true]);

        $this->actingAs($this->admin)->post('/rekap/arsip', ['term_id' => $otherTerm->id])->assertNotFound();
        $this->assertDatabaseCount('exports', 0);
    }

    public function test_spreadsheet_formulas_in_cells_are_neutralized(): void
    {
        $this->assertSame("'=HYPERLINK(\"x\")", ArchiveService::cell('=HYPERLINK("x")'));
        $this->assertSame("'@cmd", ArchiveService::cell('@cmd'));
        $this->assertSame('-5000', ArchiveService::cell(-5000));
        $this->assertSame('Ani', ArchiveService::cell('Ani'));
        $this->assertSame(['1', '0', ''], [ArchiveService::cell(true), ArchiveService::cell(false), ArchiveService::cell(null)]);
    }
}
