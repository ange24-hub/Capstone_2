<?php

namespace Tests\Feature;

use App\Models\{Barangay, BarangayRbiUpdate, RbiFormVersion, User};
use App\Services\RbiTemplateWorkbook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;
use ZipArchive;

class RbiWorkbookTemplateTest extends TestCase
{
    use RefreshDatabase;

    private function previewInput(): array
    {
        return RbiTemplateWorkbook::demoMapping() + ['version' => 0, 'name' => 'Revised household layout',
            'workbook' => new UploadedFile(resource_path('rbi/defense-sample.xlsx'), 'revised-layout.xlsx', null, null, true)];
    }

    private function sheet(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'template-test-');
        try {
            file_put_contents($path, $bytes);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            return $xml;
        } finally {
            unlink($path);
        }
    }

    private function revisedUpload(array $changes): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'revised-rbi-');
        try {
            copy(resource_path('rbi/defense-sample.xlsx'), $path);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $part = 'xl/worksheets/sheet1.xml';
            $zip->addFromString($part, strtr($zip->getFromName($part), $changes));
            $zip->close();
            return UploadedFile::fake()->createWithContent('Updated household form.xlsx', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    public function test_settings_upload_uses_workbook_headings_for_reordered_fields_and_the_normal_export(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]);
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => Barangay::firstOrFail()->id]);
        $this->actingAs($admin)->get(route('municipal.rbi-form.index'))->assertOk()->assertSee('Upload and use template');
        $data = ['version' => 0, 'workbook' => $this->revisedUpload(['Family name' => 'Given name', 'Given name' => 'Surname'])];
        $this->actingAs($staff)->post(route('municipal.rbi-template.upload'), $data)->assertForbidden();
        $this->actingAs($admin)->post(route('municipal.rbi-template.upload'), $data)->assertSessionHasNoErrors()
            ->assertRedirect(route('municipal.rbi-form.index'));
        $template = RbiFormVersion::current()->workbookTemplate;
        $this->assertSame('Updated household form', $template->name);
        $mapping = $template->mapping;
        $this->assertSame('A9', $mapping['cells']['member_first_name']);
        $this->assertSame('B9', $mapping['cells']['member_last_name']);
        $this->assertSame(3, $mapping['members']);
        $this->assertSame(2, $mapping['deaths']);
        $this->assertSame('A15', $mapping['cells']['death_deceased_name']);
        $this->actingAs($staff)->get(route('barangay.rbi-updates.residents', ['new' => 1]))->assertOk()
            ->assertSeeInOrder(['Given name', 'Surname', 'Birth date', 'Occupation']);
        $this->actingAs($staff)->post(route('barangay.rbi-updates.store'), ['reporting_month' => '2026-11',
            'rows' => [['first_name' => 'Tess', 'last_name' => 'Sample', 'household_head' => 'Head']]])->assertSessionHasNoErrors();
        $xml = $this->sheet($this->get(route('rbi-updates.export-excel', BarangayRbiUpdate::sole()))->assertOk()->getContent());
        $doc = new \DOMDocument;
        $doc->loadXML($xml);
        $xpath = new \DOMXPath($doc);
        $this->assertSame('Tess', $xpath->evaluate('string(//*[@r="A9"])'));
        $this->assertSame('Sample', $xpath->evaluate('string(//*[@r="B9"])'));
    }

    public function test_unfamiliar_heading_can_be_matched_by_name_without_reuploading_or_entering_cells(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]));
        $response = $this->post(route('municipal.rbi-template.upload'), [
            'version' => 0, 'workbook' => $this->revisedUpload(['Occupation' => 'Main livelihood']),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $url = $response->headers->get('Location');
        $this->get($url)->assertOk()->assertSee('Match the remaining headings')->assertSee('Main livelihood');
        $this->assertNull(RbiFormVersion::current()->id);
        $this->post($url, ['answers' => ['D9' => 'member_first_name']])->assertSessionHasErrors('answers.D9');
        $this->post($url, ['answers' => ['D9' => 'member_occupation']])->assertSessionHasNoErrors()->assertRedirect(route('municipal.rbi-form.index'));
        $this->assertSame('D9', RbiFormVersion::current()->workbookTemplate->mapping['cells']['member_occupation']);
    }

    public function test_actual_upload_preview_activation_older_reports_and_household_overflow(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]);
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => Barangay::firstOrFail()->id]);
        $this->actingAs($staff)->post(route('municipal.rbi-template.preview'), $this->previewInput())->assertForbidden();
        $monthly = route('barangay.rbi-updates.store');
        $row = ['household_head' => 'Head', 'first_name' => 'First', 'last_name' => 'Example', 'occupation' => 'Clerk'];
        $this->post($monthly, ['reporting_month' => '2026-09', 'rows' => [$row]])->assertSessionHasNoErrors();
        $original = BarangayRbiUpdate::sole();

        $this->actingAs($admin)->get(route('municipal.rbi-template.edit', ['demo' => 1]))->assertOk()->assertSee('B4');
        $url = $this->post(route('municipal.rbi-template.preview'), $this->previewInput())->assertSessionHasNoErrors()->assertRedirect()->headers->get('Location');
        $this->get($url)->assertOk()->assertSee('Use this template')->assertSee('Demo Encoder');
        $this->assertNull(RbiFormVersion::current()->id);
        $xml = $this->sheet($this->get($url.'?download=1')->assertOk()->getContent());
        $this->assertStringContainsString('Sample Barangay', $xml);
        $this->assertStringContainsString('mergeCell', $xml);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]))->get($url)->assertNotFound();
        $this->actingAs($admin)->post($url.'/activate')->assertSessionHasNoErrors()->assertRedirect();
        $this->get(route('municipal.rbi-form.index'))->assertOk()->assertSee('Revised household layout');
        $this->actingAs($staff)->get(route('barangay.rbi-updates.residents', ['new' => 1]))->assertOk()->assertSee('Revised household layout');
        $this->post($monthly, ['reporting_month' => '2026-10', 'rows' => [array_replace($row, ['first_name' => 'October'])]])->assertSessionHasNoErrors();
        $report = BarangayRbiUpdate::latest('id')->firstOrFail();
        $this->get(route('rbi-updates.show', $report))->assertOk()->assertSee('Download filled template');
        $xml = $this->sheet($this->get(route('rbi-updates.export-excel', $report))->assertOk()->getContent());
        $this->assertStringContainsString('October', $xml);
        $this->assertStringContainsString('RBI household record', $xml);
        $this->assertStringNotContainsString('Sample Barangay', $xml);
        $legacy = $this->sheet($this->get(route('rbi-updates.export-excel', $original))->assertOk()->getContent());
        $this->assertStringNotContainsString('RBI household record', $legacy);

        $this->actingAs($admin)->post(route('municipal.rbi-template.reset'), ['version' => 1])->assertSessionHasNoErrors();
        $this->assertNull(RbiFormVersion::current()->workbook_template_id);
        $rows = [];
        foreach (['One', 'Two', 'Three', 'Four'] as $name) {
            $rows[] = array_replace($row, ['first_name' => $name]);
        }
        $this->actingAs($staff)->put(route('barangay.rbi-updates.update', $report), ['reporting_month' => '2026-10', 'rows' => $rows])->assertSessionHasNoErrors();
        $response = $this->get(route('rbi-updates.export-excel', $report))->assertOk()->assertHeader('Content-Type', 'application/zip');
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            $this->assertSame(2, $zip->numFiles);
            $this->assertStringContainsString('Three', $this->sheet($zip->getFromName('Form-0001.xlsx')));
            $this->assertStringContainsString('Four', $this->sheet($zip->getFromName('Form-0002.xlsx')));
            $zip->close();
        } finally {
            unlink($path);
        }
    }

    public function test_invalid_destinations_and_stale_previews_do_not_publish(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]));
        $url = route('municipal.rbi-template.preview');
        foreach (['A1', 'B1', 'A9', 'XFE1', 'D1048577'] as $bad) {
            $data = $this->previewInput();
            $data['cells']['barangay'] = $bad;
            $this->post($url, $data)->assertSessionHasErrors('workbook');
        }
        $data = $this->previewInput();
        unset($data['workbook']);
        $review = $this->post($url, $data + ['demo' => 1])->assertSessionHasNoErrors()->headers->get('Location');
        $this->post(route('municipal.rbi-form.publish'), ['version' => 0, 'action' => 'rename', 'key' => 'remarks', 'label' => 'Notes'])->assertSessionHasNoErrors();
        $this->post($review.'/activate')->assertSessionHasErrors('version');
        $this->assertDatabaseCount('rbi_workbook_templates', 0);
    }
}
