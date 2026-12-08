<?php

namespace Tests\Feature;

use App\Models\{Barangay, Household, Inhabitant, PopulationReportSubmission, PopulationReportTemplate, User};
use App\Services\{PopulationSpreadsheet, PopulationSummary};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;
use ZipArchive;

class PopulationTemplateTest extends TestCase
{
    use RefreshDatabase;

    private function upload(string $section, string $bytes, int $revision = 0)
    {
        return $this->post(route('municipal.population-template.upload'), ['section' => $section, 'revision' => $revision,
            'workbook' => UploadedFile::fake()->createWithContent('Updated form.xlsx', $bytes)]);
    }

    private function sheet(string $bytes): \DOMXPath
    {
        $path = tempnam(sys_get_temp_dir(), 'pop-template-test-');
        try {
            file_put_contents($path, $bytes);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $doc = new \DOMDocument;
            $doc->loadXML($zip->getFromName('xl/worksheets/sheet1.xml'));
            $zip->close();
            return new \DOMXPath($doc);
        } finally {
            unlink($path);
        }
    }

    public function test_summary_upload_normal_export_and_signed_snapshot_keep_the_reviewed_revision(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]);
        $area = Barangay::where('name', 'Looc')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]);
        $house = Household::create(['barangay_id' => $area->id,'household_number' => '1']);
        Inhabitant::create(['barangay_id' => $area->id,'household_id' => $house->id,'first_name' => 'A','last_name' => 'B',
            'sex' => 'Female','status' => Inhabitant::STATUS_ACTIVE]);
        $this->actingAs($admin)->get(route('municipal.population-template.index'))->assertOk()->assertSee('Upload and use template');
        $bytes = $this->get(route('municipal.population-template.sample'))->assertOk()->getContent();
        $this->actingAs($staff);
        $this->upload('summary', $bytes)->assertForbidden();
        $this->actingAs($admin);
        $this->upload('summary', $bytes)->assertSessionHasNoErrors()->assertRedirect(route('municipal.population-template.index', ['section' => 'summary']));
        $this->upload('summary', $bytes)->assertSessionHasErrors('version');
        $template = PopulationReportTemplate::sole();
        $mapping = array_flip($template->mapping['cells']);
        $excel = $this->actingAs($staff)->get(route('reports.population.excel'))->assertOk();
        $xml = $this->sheet($excel->getContent());
        $this->assertSame('1', $xml->evaluate('string(//*[@r="'.$mapping['population'].'"]/*[local-name()="v"])'));
        $this->assertSame('Looc', $xml->evaluate('string(//*[@r="'.$mapping['barangay'].'"])'));
        $this->assertSame('—', $xml->evaluate('string(//*[@r="'.$mapping['indicator.citizenship-filipino.total'].'"])'));
        $token = $this->get(route('reports.population'))->assertOk()->assertSee('Updated form')->viewData('submissionPreviewToken');
        $this->actingAs($admin)->post(route('municipal.population-template.reset'), ['revision' => 1])->assertSessionHasNoErrors();
        $image = imagecreatetruecolor(240, 80);
        imagefill($image, 0, 0, imagecolorallocate($image,255,255,255));
        $ink = imagecolorallocate($image, 10, 30, 50);
        imagesetthickness($image, 3);
        imageline($image, 15, 60, 90, 15, $ink);
        imageline($image, 90, 15, 180, 60, $ink);
        ob_start(); imagepng($image); $signature = 'data:image/png;base64,'.base64_encode(ob_get_clean());
        $this->actingAs($staff)->post(route('reports.population.submissions.store'), ['preview_token' => $token, 'prepared_name' => 'Ada',
            'submitted_name' => 'Sam', 'prepared_signature_data' => $signature,'submitted_signature_data' => $signature])->assertSessionHasNoErrors();
        $submission = PopulationReportSubmission::sole();
        $this->assertEquals($template->id, $submission->snapshot['excel_template_id']);
        $saved = $this->actingAs($admin)->get(route('reports.population.submissions.excel', $submission))->assertOk();
        $this->assertSame('Ada', $this->sheet($saved->getContent())->evaluate('string(//*[@r="'.$mapping['prepared'].'"])'));
    }

    public function test_each_detail_report_has_its_own_upload_and_excel_export(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]);
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => Barangay::firstOrFail()->id]);
        foreach (array_diff(array_keys(PopulationSummary::SECTIONS), ['summary']) as $section) {
            $args = compact('section');
            $bytes = $this->actingAs($admin)->get(route('municipal.population-template.sample', $args))->assertOk()->getContent();
            $this->upload($section, $bytes)->assertSessionHasNoErrors()->assertRedirect(route('municipal.population-template.index', $args));
            $export = $this->actingAs($staff)->get(route('reports.population.excel', $args))->assertOk();
            $xml = $this->sheet($export->getContent());
            $this->assertStringContainsString('defense sample', $xml->evaluate('string(//*[@r="A1"])'));
        }
        $this->assertNull(PopulationReportTemplate::latestFor('summary'));
    }

    public function test_unfamiliar_heading_can_be_matched_without_uploading_again(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]));
        $bytes = app(PopulationSpreadsheet::class)->blankTemplate([['Revised form'], ['Registered persons', '']]);
        $url = $this->upload('summary', $bytes)->assertSessionHasNoErrors()->headers->get('Location');
        $this->get($url)->assertOk()->assertSee('Registered persons');
        $this->assertDatabaseCount('population_report_templates', 0);
        $this->post($url, ['capacity' => 1,'answers' => ['B2' => 'population']])->assertSessionHasNoErrors();
        $this->assertSame('population', PopulationReportTemplate::sole()->mapping['cells']['B2']);
    }
}
