<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\BarangayRbiUpdate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BarangayRbiUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required for isolated RBI feature tests.');
        }

        parent::setUp();
    }

    public function test_barangay_can_complete_and_submit_the_monthly_rbi_form(): void
    {
        Storage::fake('local');
        $signatureData = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
        $barangay = Barangay::where('name', 'Carnaga')->firstOrFail();
        $secretary = User::factory()->create([
            'role' => User::ROLE_BARANGAY,
            'barangay_id' => $barangay->id,
        ]);

        $this->actingAs($secretary)
            ->get(route('dashboard.barangay'))
            ->assertOk()
            ->assertSee('href="'.route('barangay.rbi-updates.index').'">Open forms', false)
            ->assertDontSee('Complete RBI Form and Submit as Word Document');

        $this->actingAs($secretary)
            ->get(route('barangay.rbi-updates.index'))
            ->assertOk()
            ->assertSee('Monthly RBI form')
            ->assertSee('Add Another Family Form')
            ->assertSee('Add Member to This Family')
            ->assertSee('Monthly Form Certification')
            ->assertSee('Household head')
            ->assertSee('Deceased inhabitants')
            ->assertSee('Barangay Carnaga');

        $this->actingAs($secretary)
            ->post(route('barangay.rbi-updates.store'), [
                'reporting_month' => '2026-08',
                'prepared_by' => 'Mercidita L. Saga',
                'attested_by' => 'Wenceslao L. Resus',
                'rows' => [[
                    'household_head' => 'Pedro Dela Cruz',
                    'inhabitant_name' => 'Dela Cruz, Ana Maria S.',
                    'sex' => 'Female',
                    'birth_date' => '2001-04-15',
                    'birth_place' => 'Tomas Oppus',
                    'civil_status' => 'Single',
                    'occupation' => 'Teacher',
                    'relationship' => 'Daughter',
                ], [
                    'household_head' => 'Juan Santos',
                    'inhabitant_name' => 'Santos, Maria L.',
                    'sex' => 'Female',
                    'relationship' => 'Spouse',
                ]],
                'deceased_rows' => [[
                    'household_head' => 'Juan Santos',
                    'deceased_name' => 'Juan Santos',
                    'death_date' => '2026-08-12',
                ]],
            ])
            ->assertRedirect()->assertSessionHasNoErrors();

        $update = BarangayRbiUpdate::firstOrFail();
        $this->assertSame(BarangayRbiUpdate::STATUS_DRAFT, $update->status);
        $this->assertNull($update->prepared_signature_path);
        $this->assertNull($update->attested_signature_path);
        $this->get(route('barangay.rbi-updates.certification', ['rbiUpdate' => $update, 'action' => 'submit']))
            ->assertOk()->assertSee('Upload signature');
        $this->post(route('barangay.rbi-updates.submit', $update), [
            'prepared_signature_data' => $signatureData,
            'attested_signature_data' => $signatureData,
        ])->assertRedirect(route('barangay.rbi-updates.index', ['new' => 1]))
            ->assertSessionHasNoErrors()->assertSessionHas('submitted_rbi_update_id');
        $update->refresh();

        $this->assertSame('Carnaga', $update->barangay_name);
        $this->assertSame('Pedro Dela Cruz', $update->household_head);
        $this->assertSame('2026-08', $update->reporting_month->format('Y-m'));
        $this->assertSame(BarangayRbiUpdate::STATUS_SUBMITTED, $update->status);
        $this->assertNull($update->families);
        $this->assertCount(2, $update->rows);
        $this->assertSame('Pedro Dela Cruz', $update->rows[0]['household_head']);
        $this->assertSame('Juan Santos', $update->rows[1]['household_head']);
        $this->assertSame('Dela Cruz, Ana Maria S.', $update->rows[0]['inhabitant_name']);
        $this->assertSame('Juan Santos', $update->deceased_rows[0]['deceased_name']);
        $this->assertCount(2, $update->rbiFamilies);
        $this->assertSame('Juan Santos', $update->rbiFamilies->last()->deceasedRecords->first()->deceased_name);
        Storage::disk('local')->assertExists($update->prepared_signature_path);
        Storage::disk('local')->assertExists($update->attested_signature_path);

        $this->actingAs($secretary)
            ->get(route('barangay.rbi-updates.index', ['new' => 1]))
            ->assertOk()
            ->assertSee('report submitted')
            ->assertSee('View Submitted Form')
            ->assertSee('Download Consolidated PDF')
            ->assertSee('Download Excel Copy')
            ->assertDontSee('Pedro Dela Cruz');

        $municipal = User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]);

        $this->actingAs($municipal)
            ->get(route('dashboard.municipal'))
            ->assertOk()
            ->assertSee('aria-label="Latest RBI report received"', false)
            ->assertSee('href="'.route('rbi-updates.show', $update).'"', false)
            ->assertSee('Carnaga')
            ->assertSee('August 2026')
            ->assertSee('id="decision-support"', false);

        $this->actingAs($municipal)
            ->get(route('rbi-updates.show', $update))
            ->assertOk()
            ->assertSee('RBI Monthly Form')
            ->assertSee('Excel preview')
            ->assertSee('Monthly RBI spreadsheet')
            ->assertSee('Certified Correct:')
            ->assertSee('Pedro Dela Cruz')
            ->assertSee('Juan Santos')
            ->assertSee('B. Name of Deceased Registered Brgy. Inhabitant')
            ->assertSee('Ana Maria S.')
            ->assertSee('Juan Santos');

        $pdfResponse = $this->actingAs($municipal)
            ->get(route('rbi-updates.export-pdf', $update))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $pdfDocument = $pdfResponse->getContent();
        $this->assertStringStartsWith('%PDF-', $pdfDocument);
        $this->assertStringContainsString('RBI_Carnaga_August_2026.pdf', $pdfResponse->headers->get('content-disposition'));

        $this->actingAs($municipal)
            ->get(route('rbi-updates.signature', [$update, 'secretary']))
            ->assertOk();

        $this->actingAs($municipal)
            ->get(route('rbi-updates.signature', [$update, 'captain']))
            ->assertOk();

        $wordResponse = $this->actingAs($municipal)
            ->get(route('rbi-updates.export-word', $update))
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

        $wordDocument = $wordResponse->streamedContent();
        $this->assertStringStartsWith('PK', $wordDocument);

        $temporaryDocument = tempnam(sys_get_temp_dir(), 'rbi-test-');
        file_put_contents($temporaryDocument, $wordDocument);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($temporaryDocument));
        $documentXml = $zip->getFromName('word/document.xml');
        $documentRelationships = $zip->getFromName('word/_rels/document.xml.rels');
        $sealImage = $zip->getFromName('word/media/tomas-oppus-seal.png');
        $zip->close();
        unlink($temporaryDocument);

        $this->assertStringContainsString('RECORD OF BARANGAY INHABITANTS BY HOUSEHOLD', $documentXml);
        $this->assertStringContainsString('DATE ACCOMPLISHED:', $documentXml);
        $headerXml = strstr($documentXml, '<w:tbl>', true);
        $this->assertStringContainsString('A. REGION: VIII', $headerXml);
        $this->assertStringContainsString('DATE ACCOMPLISHED:', $headerXml);
        $this->assertStringNotContainsString('<w:pBdr>', $headerXml);
        $this->assertStringContainsString('Household head', $documentXml);
        $this->assertStringContainsString('Pedro Dela Cruz', $documentXml);
        $this->assertStringContainsString('Juan Santos', $documentXml);
        $this->assertStringContainsString('<w:tblW w:w="13500"', $documentXml);
        $this->assertStringContainsString('<w:pgSz w:w="15840" w:h="12240" w:orient="landscape"', $documentXml);
        $this->assertStringContainsString('tomas-oppus-seal.png', $documentRelationships);
        $this->assertNotFalse($sealImage);
        $this->assertStringNotContainsString('Family Form 1', $documentXml);
        $this->assertSame(2, substr_count($documentXml, 'RECORD OF BARANGAY INHABITANTS BY HOUSEHOLD'));
        $this->assertSame(1, substr_count($documentXml, '<w:br w:type="page"/>'));
        $this->assertSame(2, substr_count($documentXml, 'Mercidita L. Saga'));
        $this->assertSame(2, substr_count($documentXml, 'Wenceslao L. Resus'));
    }

    public function test_history_owner_can_edit_and_delete_monthly_forms(): void
    {
        $area = Barangay::firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]);
        $other = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]);
        $history = route('barangay.rbi-updates.history');
        $this->actingAs($staff);
        foreach (['2025-08', '2026-08'] as $month) {
            $data = ['reporting_month' => $month, 'rows' => [['inhabitant_name' => 'Resident Example']]];
            $this->post(route('barangay.rbi-updates.store'), $data)->assertSessionHasNoErrors();
            $report = BarangayRbiUpdate::sole();
            if ($month === '2025-08') {
                $report->update(['status' => BarangayRbiUpdate::STATUS_ADDED, 'consolidated_at' => now()]);
            }
            $edit = route('barangay.rbi-updates.residents', ['edit' => $report->id]);
            $delete = route('barangay.rbi-updates.destroy', $report);
            $this->get($history)->assertOk()->assertSee($edit, false)->assertSee($delete, false);
            $this->get($edit)->assertOk()->assertSee('Resident');
            $this->put(route('barangay.rbi-updates.update', $report), $data + ['prepared_by' => 'Updated Encoder'])
                ->assertSessionHasNoErrors();
            $this->assertSame('Updated Encoder', $report->fresh()->prepared_by);
            $this->assertSame($report->status, $report->fresh()->status);
            $registry = \App\Models\NewInhabitant::create(['barangay_id' => $area->id, 'household_number' => '1',
                'first_name' => 'Resident', 'last_name' => 'Example', 'submitted_rbi_update_id' => $report->id]);
            $this->actingAs($other)->delete($delete)->assertForbidden();
            $this->actingAs($staff)->delete($delete)->assertRedirect($history);
            $this->assertModelMissing($report);
            $this->assertNull($registry->fresh()->submitted_rbi_update_id);
            $this->assertDatabaseMissing('barangay_rbi_families', ['barangay_rbi_update_id' => $report->id]);
        }
    }

    public function test_barangay_logo_carries_forward_and_each_report_keeps_its_saved_copy(): void
    {
        Storage::fake('local');
        $area = Barangay::where('name', 'Carnaga')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]);
        $this->actingAs($staff);
        $form = route('barangay.rbi-updates.residents', ['new' => 1]);
        $store = route('barangay.rbi-updates.store');
        $draft = ['form_section' => 'monthly', 'no_new_residents' => '1'];
        $this->post($store, $draft + ['reporting_month' => '2026-07', 'report_logo' => UploadedFile::fake()->image('first.png')])->assertSessionHasNoErrors();
        $first = BarangayRbiUpdate::sole();
        $this->assertSame($first->logo_path, $area->fresh()->logo_path);
        $this->get($form)->assertOk()->assertSee($first->logoDataUri(), false);
        $this->post($store, $draft + ['reporting_month' => '2026-08'])->assertSessionHasNoErrors();
        $second = BarangayRbiUpdate::latest('id')->firstOrFail();
        $this->assertSame($first->logo_path, $second->logo_path);
        $this->put(route('barangay.rbi-updates.update', $second), $draft + ['reporting_month' => '2026-08',
            'report_logo' => UploadedFile::fake()->image('second.jpg')])->assertSessionHasNoErrors();
        $second->refresh();
        $this->assertNotSame($first->logo_path, $second->logo_path);
        $this->get($form)->assertOk()->assertSee($second->logoDataUri(), false);
        $this->post($store, $draft + ['reporting_month' => '2026-09', 'remove_report_logo' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($area->fresh()->logo_path);
        $this->get($form)->assertOk()->assertDontSee($second->logoDataUri(), false);
        $this->assertSame($first->logo_path, $first->fresh()->logo_path);
        $this->assertSame($second->logo_path, $second->fresh()->logo_path);
    }

    public function test_report_logo_can_be_replaced_removed_and_exported_left_of_the_heading(): void
    {
        Storage::fake('local');
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => Barangay::firstOrFail()->id]);
        $this->actingAs($staff)->get(route('barangay.rbi-updates.residents', ['new' => 1]))
            ->assertOk()->assertSee('name="report_logo"', false);
        $data = ['reporting_month' => '2026-08', 'rows' => [['inhabitant_name' => 'Example Resident']]];
        $this->post(route('barangay.rbi-updates.store'), $data + ['report_logo' => UploadedFile::fake()->create('notes.txt')])
            ->assertSessionHasErrors('report_logo');
        $this->post(route('barangay.rbi-updates.store'), $data + ['report_logo' => UploadedFile::fake()->image('seal.jpg', 40, 20)])
            ->assertSessionHasNoErrors();
        $report = BarangayRbiUpdate::sole();
        $firstPath = $report->logo_path;
        $this->put(route('barangay.rbi-updates.update', $report), $data)->assertSessionHasNoErrors();
        $this->assertSame($firstPath, $report->fresh()->logo_path);
        $this->put(route('barangay.rbi-updates.update', $report), $data + ['report_logo' => UploadedFile::fake()->image('new.png', 20, 40)])
            ->assertSessionHasNoErrors();
        $report->refresh();
        $this->assertNotSame($firstPath, $report->logo_path);
        $this->get(route('rbi-updates.show', $report))->assertOk()
            ->assertSeeInOrder([$report->logoDataUri(), BarangayRbiUpdate::DOCUMENT_TITLE], false)
            ->assertDontSee('Republic of the Philippines');
        $pdf = $this->get(route('rbi-updates.export-pdf', $report))->assertOk()->getContent();
        $this->assertStringContainsString('/Subtype /Image', $pdf);
        foreach (['word' => 'word/media/rbi-logo.png', 'excel' => 'xl/media/logo.png'] as $format => $image) {
            $response = $this->get(route('rbi-updates.export-'.$format, $report))->assertOk();
            $path = tempnam(sys_get_temp_dir(), 'rbi-logo-test');
            try {
                file_put_contents($path, $format === 'word' ? $response->streamedContent() : $response->getContent());
                $zip = new \ZipArchive;
                $this->assertTrue($zip->open($path));
                $this->assertSame(Storage::get($report->logo_path), $zip->getFromName($image));
                $xml = $zip->getFromName($format === 'word' ? 'word/document.xml' : 'xl/worksheets/sheet1.xml');
                $this->assertStringNotContainsString('Republic of the Philippines', $xml);
                if ($format === 'word') {
                    $header = simplexml_load_string($xml);
                    $this->assertCount(1, $header->xpath('//w:p[w:r/w:drawing]/w:r/w:t[normalize-space(.)="'.BarangayRbiUpdate::DOCUMENT_TITLE.'"]'));
                    $this->assertCount(1, $header->xpath('//w:drawing'));
                } else {
                    $drawing = simplexml_load_string($zip->getFromName('xl/drawings/drawing1.xml'));
                    $anchors = $drawing->xpath('//xdr:oneCellAnchor/xdr:from/xdr:col');
                    $this->assertCount(1, $anchors);
                    $this->assertGreaterThan(0, (int) $anchors[0]);
                    $this->assertSame('0', (string) $drawing->xpath('//xdr:oneCellAnchor/xdr:from/xdr:row')[0]);
                    $this->assertStringContainsString('<mergeCell ref="A1:O1"', $xml);
                    $this->assertMatchesRegularExpression('/<c r="A1"[^>]*><is><t[^>]*> +'.BarangayRbiUpdate::DOCUMENT_TITLE.'<\/t>/', $xml);
                }
                $zip->close();
            } finally {
                unlink($path);
            }
        }
        $this->get(route('barangay.rbi-updates.residents', ['edit' => $report->id]))
            ->assertOk()->assertSee('Remove logo')->assertSee($report->logoDataUri(), false);
        $logo = $report->logoDataUri();
        $this->put(route('barangay.rbi-updates.update', $report), $data + ['remove_report_logo' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertNull($report->fresh()->logo_path);
        $this->get(route('rbi-updates.show', $report))->assertOk()
            ->assertDontSee($logo, false)->assertSee(BarangayRbiUpdate::DOCUMENT_TITLE)->assertDontSee('Republic of the Philippines');
        $pdf = $this->get(route('rbi-updates.export-pdf', $report))->assertOk()->getContent();
        $this->assertStringNotContainsString('/Subtype /Image', $pdf);
    }

    public function test_barangay_can_save_multiple_family_forms_in_one_monthly_draft(): void
    {
        $barangay = Barangay::where('name', 'Carnaga')->firstOrFail();
        $secretary = User::factory()->create([
            'role' => User::ROLE_BARANGAY,
            'barangay_id' => $barangay->id,
        ]);

        $rows = [
            [
                'household_head' => 'Dela Cruz Family',
                'inhabitant_name' => 'Ana Dela Cruz',
                'relationship' => 'Child',
            ],
            [
                'household_head' => 'Santos Family',
                'inhabitant_name' => 'Juan Santos',
                'relationship' => 'Child',
            ],
        ];

        $this->actingAs($secretary)
            ->post(route('barangay.rbi-updates.store'), [
                'reporting_month' => '2026-08',
                'rows' => $rows,
            ])
            ->assertRedirect();

        $this->assertDatabaseCount('barangay_rbi_updates', 1);
        $this->assertDatabaseHas('barangay_rbi_updates', [
            'barangay_user_id' => $secretary->id,
            'household_head' => 'Dela Cruz Family',
            'status' => BarangayRbiUpdate::STATUS_DRAFT,
        ]);

        $draft = BarangayRbiUpdate::where('barangay_user_id', $secretary->id)->firstOrFail();
        $this->assertNull($draft->families);
        $this->assertCount(2, $draft->rows);

        $this->actingAs($secretary)
            ->get(route('barangay.rbi-updates.index', ['edit' => $draft->id]))
            ->assertOk()
            ->assertSee($draft->reporting_month->format('F Y').' · Draft')
            ->assertSee('Dela Cruz Family')
            ->assertSee('Santos Family');

        $this->get(route('barangay.rbi-updates.history'))->assertOk()->assertSee('Monthly forms');
    }

    public function test_large_family_continues_before_the_next_household_starts(): void
    {
        $barangay = Barangay::where('name', 'Carnaga')->firstOrFail();
        $secretary = User::factory()->create([
            'role' => User::ROLE_BARANGAY,
            'barangay_id' => $barangay->id,
        ]);
        $report = BarangayRbiUpdate::create([
            'barangay_user_id' => $secretary->id,
            'barangay_name' => 'Carnaga',
            'reporting_month' => '2026-08-01',
            'status' => BarangayRbiUpdate::STATUS_DRAFT,
        ]);
        $largeFamily = $report->rbiFamilies()->create([
            'household_head' => 'Juan Dela Cruz',
            'position' => 0,
        ]);

        foreach (range(1, 8) as $position) {
            $largeFamily->members()->create([
                'inhabitant_name' => 'Dela Cruz Member '.$position,
                'relationship' => $position === 1 ? 'Head' : 'Child',
                'position' => $position - 1,
            ]);
        }

        $nextFamily = $report->rbiFamilies()->create([
            'household_head' => 'Roberto Santos',
            'position' => 1,
        ]);
        $nextFamily->members()->create([
            'inhabitant_name' => 'Roberto Santos',
            'relationship' => 'Head',
            'position' => 0,
        ]);

        $report->load(['rbiFamilies.members', 'rbiFamilies.deceasedRecords', 'deceasedRecords']);
        $controller = app(\App\Http\Controllers\BarangayRbiUpdateController::class);
        $method = new \ReflectionMethod($controller, 'pdfPages');
        $pages = $method->invoke($controller, $report);

        $this->assertCount(3, $pages);
        $this->assertSame('Juan Dela Cruz', $pages[0]['household_head']);
        $this->assertCount(7, $pages[0]['members']);
        $this->assertSame('Juan Dela Cruz', $pages[1]['household_head']);
        $this->assertTrue($pages[1]['continued']);
        $this->assertCount(1, $pages[1]['members']);
        $this->assertSame('Roberto Santos', $pages[2]['household_head']);
        $this->assertFalse($pages[2]['continued']);
    }

    public function test_submitted_monthly_form_can_be_reopened_and_updated_for_both_dashboards(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('rbi-signatures/secretary.png', 'signature');
        Storage::disk('local')->put('rbi-signatures/captain.png', 'signature');
        $barangay = Barangay::where('name', 'Carnaga')->firstOrFail();
        $secretary = User::factory()->create([
            'role' => User::ROLE_BARANGAY,
            'barangay_id' => $barangay->id,
        ]);
        $report = BarangayRbiUpdate::create([
            'barangay_user_id' => $secretary->id,
            'barangay_name' => $barangay->name,
            'household_head' => 'Dela Cruz Family',
            'reporting_month' => '2026-08-01',
            'prepared_by' => 'Secretary Name',
            'prepared_signature_path' => 'rbi-signatures/secretary.png',
            'attested_by' => 'Captain Name',
            'attested_signature_path' => 'rbi-signatures/captain.png',
            'status' => BarangayRbiUpdate::STATUS_SUBMITTED,
            'rows' => [[
                'household_head' => 'Dela Cruz Family',
                'inhabitant_name' => 'Ana Dela Cruz',
            ]],
            'submitted_at' => now()->subHour(),
        ]);

        $this->actingAs($secretary)
            ->get(route('barangay.rbi-updates.index', ['edit' => $report->id]))
            ->assertOk()
            ->assertSee('August 2026 · Submitted')
            ->assertSee('Ana Dela Cruz')
            ->assertSee('Save Updated Monthly Form');

        $this->actingAs($secretary)
            ->put(route('barangay.rbi-updates.update', $report), [
                'reporting_month' => '2026-08',
                'prepared_by' => 'Secretary Name',
                'attested_by' => 'Captain Name',
                'rows' => [[
                    'household_head' => 'Dela Cruz Family',
                    'inhabitant_name' => 'Ana Dela Cruz',
                ], [
                    'household_head' => 'Santos Family',
                    'inhabitant_name' => 'Juan Santos',
                ]],
                'submit_to_municipal' => '1',
            ])
            ->assertRedirect(route('barangay.rbi-updates.index', ['new' => 1]))
            ->assertSessionHas('status', 'Monthly RBI form submitted successfully. The form below is now ready for a new report.');

        $this->assertDatabaseCount('barangay_rbi_updates', 1);
        $report->refresh();
        $this->assertSame(BarangayRbiUpdate::STATUS_SUBMITTED, $report->status);
        $this->assertCount(2, $report->rows);
        $this->assertSame('Santos Family', $report->rows[1]['household_head']);

        $this->actingAs($secretary)
            ->get(route('barangay.rbi-updates.index', ['new' => 1]))
            ->assertOk()
            ->assertSee('report submitted')
            ->assertDontSee('Ana Dela Cruz')
            ->assertDontSee('Juan Santos');

        $this->actingAs($secretary)
            ->get(route('dashboard.barangay'))
            ->assertOk()
            ->assertSee('href="'.route('barangay.rbi-updates.index').'"', false);

        $this->get(route('barangay.rbi-updates.index'))
            ->assertOk()
            ->assertSee('href="'.route('barangay.rbi-updates.history').'"', false);

        $this->get(route('barangay.rbi-updates.history'))
            ->assertOk()
            ->assertSee('Monthly forms')
            ->assertSee('Edit form')
            ->assertSee('href="'.route('barangay.rbi-updates.residents', ['edit' => $report->id]).'"', false);

        $municipal = User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]);
        $this->actingAs($municipal)
            ->get(route('dashboard.municipal'))
            ->assertOk()
            ->assertSee('Carnaga')
            ->assertSee('2 family/families');

        $this->actingAs($municipal)
            ->get(route('rbi-updates.show', $report))
            ->assertOk()
            ->assertSee('Ana Dela Cruz')
            ->assertSee('Juan Santos');
    }
}
