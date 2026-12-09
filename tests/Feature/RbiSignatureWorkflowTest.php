<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\BarangayRbiUpdate;
use App\Models\Household;
use App\Models\Inhabitant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RbiSignatureWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function staff(): User
    {
        $barangay = Barangay::where('name', 'San Isidro')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $barangay->id]);
        $this->actingAs($staff);
        return $staff;
    }

    private function payload(string $section = 'residents'): array
    {
        return ['form_section' => $section, 'reporting_month' => '2026-09',
            'prepared_by' => 'Example Encoder', 'certified_by' => 'Example Secretary', 'attested_by' => 'Example Captain',
            'rows' => [['household_head' => 'Example, Parent', 'inhabitant_name' => 'Example, Parent',
                'sex' => 'Female', 'birth_date' => '1990-01-01', 'relationship' => 'Head']],
            'deceased_rows' => [['deceased_name' => 'Other, Person', 'death_date' => '2026-09-01']]];
    }

    private function draft(): BarangayRbiUpdate
    {
        $this->staff();
        $this->post(route('barangay.rbi-updates.store'), $this->payload())->assertSessionHasNoErrors();
        return BarangayRbiUpdate::sole();
    }

    public function test_monthly_form_saves_the_preparer_and_reuses_editable_barangay_signer_names(): void
    {
        $this->staff();
        $form = route('barangay.rbi-updates.residents', ['new' => 1]);
        $this->get($form)->assertOk()->assertSee('name="prepared_role" type="text" value="BHW / Encoder"', false);
        $first = $this->payload('monthly') + ['prepared_role' => 'RBI Clerk'];
        $this->post(route('barangay.rbi-updates.store'), $first)->assertSessionHasNoErrors();
        $report = BarangayRbiUpdate::sole();
        $this->assertSame('RBI Clerk', $report->prepared_role);
        $this->assertSame('Example Encoder', $report->prepared_by);

        $this->get($form)->assertOk()->assertSee('value="Example Secretary"', false)->assertSee('value="Example Captain"', false);
        $next = array_replace($first, ['reporting_month' => '2026-10', 'rows' => [], 'deceased_rows' => [],
            'no_new_residents' => '1', 'certified_by' => 'Second Secretary', 'attested_by' => 'Second Captain']);
        $this->post(route('barangay.rbi-updates.store'), $next)->assertSessionHasNoErrors();
        $this->get($form)->assertOk()->assertSee('value="Second Secretary"', false)->assertSee('value="Second Captain"', false);
        $this->get(route('barangay.rbi-updates.residents', ['edit' => $report->id]))->assertOk()
            ->assertSee('value="Example Secretary"', false)->assertSee('value="Example Captain"', false);
        $first['prepared_role'] = 'Records Officer';
        $first['prepared_by'] = 'Second Encoder';
        $this->put(route('barangay.rbi-updates.update', $report), $first)->assertSessionHasNoErrors();
        $report->refresh();
        $this->assertSame('Records Officer', $report->preparedRoleLabel());
        $this->assertSame('Second Encoder', $report->prepared_by);
        $this->get($form)->assertSee('value="Second Secretary"', false);
        $other = Barangay::where('name', 'Looc')->firstOrFail();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $other->id]))
            ->get($form)->assertOk()->assertDontSee('Second Secretary')->assertDontSee('Second Captain');
    }

    public function test_monthly_form_saves_drawn_and_uploaded_signatures_before_submission(): void
    {
        $this->staff();
        $this->get(route('barangay.rbi-updates.index'))->assertOk()
            ->assertSeeInOrder(['name="prepared_by"', 'name="prepared_signature_upload"', '<canvas',
                'name="certified_by"', 'name="certified_signature_upload"', '<canvas',
                'name="attested_by"', 'name="attested_signature_upload"', '<canvas'], false)
            ->assertSee('rbi-signatures.js');

        $image = imagecreatetruecolor(300, 120);
        imagefill($image, 0, 0, imagecolorallocate($image, 225, 215, 185));
        imagefilledrectangle($image, 210, 30, 275, 43, imagecolorallocate($image, 20, 35, 75));
        ob_start();
        imagejpeg($image);
        $upload = UploadedFile::fake()->createWithContent('signature.jpg', ob_get_clean());
        $payload = $this->payload('monthly');
        $this->post(route('barangay.rbi-updates.store'), $payload + [
            'prepared_signature_data' => self::SIGNATURE, 'certified_signature_upload' => $upload,
        ])->assertSessionHasNoErrors();
        $report = BarangayRbiUpdate::sole();
        $this->assertSame('draft', $report->status);
        $this->assertNull($report->submitted_at);
        $this->assertNull($report->attested_signature_path);
        Storage::assertExists($report->prepared_signature_path);
        $png = imagecreatefromstring(Storage::get($report->certified_signature_path));
        $this->assertSame(127, imagecolorat($png, 0, 0) >> 24);
        $this->assertLessThan(10, imagecolorat($png, 180, 36) >> 24);

        $this->get(route('barangay.rbi-updates.residents', ['edit' => $report->id]))->assertOk()
            ->assertSee(route('rbi-updates.signature', [$report, 'certified']));
        $this->post(route('barangay.rbi-updates.submit', $report))->assertSessionHasErrors('attested_signature_data');
        $this->put(route('barangay.rbi-updates.update', $report), $payload + [
            'attested_signature_data' => self::SIGNATURE,
        ])->assertSessionHasNoErrors();
        $this->post(route('barangay.rbi-updates.submit', $report))->assertSessionHasNoErrors();
        $this->assertSame('submitted', $report->fresh()->status);
        $this->assertSame($report->certified_signature_path, $report->fresh()->certified_signature_path);
        $this->assertCount(3, Storage::allFiles('rbi-signatures'));
    }

    public function test_history_actions_open_upload_and_draw_step_for_the_saved_report(): void
    {
        $report = $this->draft();
        foreach (['submit', 'consolidate'] as $action) {
            $url = route('barangay.rbi-updates.certification', ['rbiUpdate' => $report, 'action' => $action]);
            $this->get(route('barangay.rbi-updates.history'))->assertOk()->assertSee($url);
            $this->get($url)->assertOk()->assertSee('enctype="multipart/form-data"', false)
                ->assertSee('name="prepared_signature_upload"', false)->assertSee('<canvas', false)
                ->assertSee('name="prepared_role" type="text" value="BHW / Encoder"', false)
                ->assertSee('Example Captain')->assertSee('rbi-signatures.js');
        }
        $this->assertSame('draft', $report->fresh()->status);
        $this->assertSame([], Storage::allFiles('rbi-signatures'));
    }

    public function test_uploaded_signatures_are_saved_at_submission_and_exported(): void
    {
        $report = $this->draft();
        $this->post(route('barangay.rbi-updates.submit', $report), [
            'prepared_by' => 'Edited Encoder Name',
            'prepared_role' => 'Barangay Health Worker',
            'prepared_signature_upload' => UploadedFile::fake()->image('encoder.jpg'),
            'certified_signature_upload' => UploadedFile::fake()->image('secretary.png'),
            'attested_signature_upload' => UploadedFile::fake()->image('captain.png'),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $report->refresh();
        $this->assertSame('submitted', $report->status);
        $this->assertNotNull($report->submitted_at);
        $this->assertSame('Edited Encoder Name', $report->prepared_by);
        $this->assertSame('Barangay Health Worker', $report->prepared_role);
        $this->assertSame('Example Secretary', $report->certified_by);
        $this->assertSame('Example Captain', $report->attested_by);
        $this->get(route('rbi-updates.show', $report))->assertOk()
            ->assertSee('Edited Encoder Name')->assertSee('Barangay Health Worker');
        foreach (['prepared', 'certified', 'attested'] as $type) {
            Storage::assertExists($report->{$type.'_signature_path'});
        }
        $this->get(route('rbi-updates.signature', [$report, 'secretary']))->assertOk()->assertHeader('content-type', 'image/png');
        $this->get(route('rbi-updates.export-pdf', $report))->assertOk()->assertHeader('content-type', 'application/pdf');
        $word = $this->get(route('rbi-updates.export-word', $report))->assertOk()->streamedContent();
        $this->assertStringContainsString('secretary-signature.png', $word);
        $this->assertStringContainsString('certified-signature.png', $word);
    }

    public function test_consolidation_collects_signatures_and_later_submission_reuses_them(): void
    {
        $report = $this->draft();
        $this->post(route('barangay.rbi-updates.add-to-registry', $report), [
            'prepared_role' => 'Health Worker',
            'prepared_signature_data' => self::SIGNATURE, 'attested_signature_data' => self::SIGNATURE,
        ])->assertSessionHasNoErrors()->assertRedirect(route('barangay.rbi-updates.history'));
        $report->refresh();
        $this->assertNotNull($report->consolidated_at);
        $this->assertSame(1, Inhabitant::count());
        $this->assertNotEmpty($report->rows[0]['inhabitant_id']);
        $paths = [$report->prepared_signature_path, $report->attested_signature_path];
        $this->post(route('barangay.rbi-updates.submit', $report))->assertSessionHasNoErrors();
        $report->refresh();
        $this->assertSame('submitted', $report->status);
        $this->assertSame($paths, [$report->prepared_signature_path, $report->attested_signature_path]);
        $this->assertSame('Health Worker', $report->prepared_role);
        $this->assertCount(2, Storage::allFiles('rbi-signatures'));
    }

    public function test_saving_changes_preserves_existing_signatures_without_replacing_them(): void
    {
        $report = $this->draft();
        Storage::put('rbi-signatures/existing.png', base64_decode(explode(',', self::SIGNATURE)[1]));
        $report->update(['prepared_signature_path' => 'rbi-signatures/existing.png']);
        $this->put(route('barangay.rbi-updates.update', $report), $this->payload())
            ->assertSessionHasNoErrors();
        $this->put(route('barangay.rbi-updates.update', $report), array_replace($this->payload(), [
            'prepared_by' => 'Different Encoder',
        ]))->assertSessionHasErrors('prepared_signature_data');
        $this->assertSame('rbi-signatures/existing.png', $report->fresh()->prepared_signature_path);
        $this->assertNull($report->fresh()->attested_signature_path);
        $this->assertCount(1, Storage::allFiles('rbi-signatures'));
    }

    public function test_missing_or_invalid_signatures_do_not_submit_or_create_registry_records(): void
    {
        $report = $this->draft();
        foreach (['submit', 'add-to-registry'] as $action) {
            $url = route('barangay.rbi-updates.'.$action, $report);
            $this->post($url)->assertSessionHasErrors(['prepared_signature_data', 'attested_signature_data']);
            $this->post($url, ['prepared_signature_data' => self::SIGNATURE,
                'attested_signature_upload' => UploadedFile::fake()->create('invalid.png', 1, 'image/png')])
                ->assertSessionHasErrors('attested_signature_upload');
            $this->post($url, ['prepared_signature_data' => self::SIGNATURE,
                'attested_signature_upload' => UploadedFile::fake()->image('large.jpg')->size(2049)])
                ->assertSessionHasErrors('attested_signature_upload');
            $this->post($url, ['prepared_signature_data' => self::SIGNATURE, 'attested_signature_data' => self::SIGNATURE,
                'certified_signature_data' => 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\ninvalid")])
                ->assertSessionHasErrors('certified_signature_data');
            $this->post($url, ['prepared_signature_data' => self::SIGNATURE, 'attested_signature_data' => self::SIGNATURE,
                'prepared_signature_upload' => UploadedFile::fake()->image('both.png')])
                ->assertSessionHasErrors('prepared_signature_data');
        }
        $this->assertSame('draft', $report->fresh()->status);
        $this->assertNull($report->fresh()->submitted_at);
        $this->assertSame(0, Inhabitant::count());
        $this->assertSame(0, Household::count());
        $this->assertSame([], Storage::allFiles('rbi-signatures'));
    }

    public function test_signatures_follow_the_signer_across_forms_and_replacement_keeps_the_original(): void
    {
        $first = $this->draft();
        $img = imagecreatetruecolor(560, 300);
        imagefill($img, 0, 0, imagecolorallocate($img, 241, 232, 209));
        imagefilledrectangle($img, 415, 88, 507, 105, imagecolorallocate($img, 17, 38, 82));
        ob_start();
        imagejpeg($img);
        $jpeg = ob_get_clean();
        $preview = $this->post(route('barangay.signature-preview'), ['image' => UploadedFile::fake()->createWithContent('ink.jpg', $jpeg)])
            ->assertOk()->assertHeader('content-type', 'image/png');
        $frame = imagecreatefromstring($preview->getContent());
        $this->assertSame(127, imagecolorat($frame, 0, 0) >> 24);
        $this->assertLessThan(10, imagecolorat($frame, 180, 36) >> 24);
        $post = [];
        foreach (['prepared','certified','attested'] as $slot) {
            $post[$slot.'_signature_upload'] = UploadedFile::fake()->createWithContent($slot.'.jpg', $jpeg);
        }
        $this->post(route('barangay.rbi-updates.submit', $first), $post)->assertSessionHasNoErrors();
        $first->refresh();
        $original = Storage::get($first->attested_signature_path);
        $new = $first->replicate();
        $new->forceFill(['reporting_month'=>'2026-10-01', 'status'=>'draft', 'submitted_at'=>null,
            'rows'=>[], 'deceased_rows'=>[], 'prepared_signature_path'=>null, 'certified_signature_path'=>null, 'attested_signature_path'=>null])->save();
        $view = $this->get(route('barangay.rbi-updates.certification', [$new, 'action'=>'submit']))->assertOk();
        $saved = $view->viewData('savedSignatures');
        $this->assertSame('Example Encoder', $saved['prepared']['name']);
        $population = app(\App\Services\PopulationReportSignatures::class)->savedFor(auth()->user());
        $this->assertSame('Example Secretary', $population['prepared']['name']);
        $this->assertSame('Example Captain', $population['submitted']['name']);
        $this->assertSame($saved['certified']['image'], $population['prepared']['image']);
        $this->post(route('barangay.rbi-updates.submit', $new), [
            'confirm_no_activity'=>1, 'prepared_default_token'=>$saved['prepared']['token'],
            'certified_default_token'=>$saved['certified']['token'],
            'attested_signature_data'=>self::SIGNATURE,
        ])->assertSessionHasNoErrors();
        $new->refresh();
        $this->assertSame($first->prepared_signature_path, $new->prepared_signature_path);
        $this->assertNotSame($first->attested_signature_path, $new->attested_signature_path);
        $this->assertSame($original, Storage::get($first->fresh()->attested_signature_path));
        $this->assertSame($new->attested_signature_path, \App\Services\SignerDefaults::forUser(auth()->user())['attested']['path']);
    }

    public function test_new_inhabitants_report_collects_signatures_and_downloads_the_signed_pdf(): void
    {
        $staff = $this->staff();
        $this->post(route('registry.new-inhabitant-monthly-reports.store'), [
            'reporting_month'=>'2026-10', 'families'=>[['household_number'=>'7', 'members'=>[
                ['last_name'=>'Sample', 'first_name'=>'Resident', 'sex'=>'Female'],
            ]]],
        ])->assertSessionHasNoErrors();
        $this->get(route('registry.new-inhabitant-monthly-reports.sign', '2026-10'))->assertOk()->assertSee('prepared_signature_upload');
        $this->post(route('registry.new-inhabitant-monthly-reports.submit', '2026-10'), [
            'prepared_by'=>'Test Encoder', 'attested_by'=>'Test Captain',
            'prepared_signature_data'=>self::SIGNATURE, 'attested_signature_data'=>self::SIGNATURE,
        ])->assertSessionHasNoErrors();
        $report = BarangayRbiUpdate::where('barangay_user_id', $staff->id)->sole();
        $this->assertNotNull($report->prepared_signature_path);
        $this->get(route('registry.new-inhabitant-monthly-reports.pdf', '2026-10'))->assertOk()->assertHeader('content-type','application/pdf');
    }

    public function test_another_account_cannot_collect_or_upload_signatures_for_a_report(): void
    {
        $report = $this->draft();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $report->barangayUser->barangay_id]));
        $this->get(route('barangay.rbi-updates.certification', ['rbiUpdate' => $report, 'action' => 'submit']))->assertForbidden();
        foreach (['submit', 'add-to-registry'] as $action) {
            $this->post(route('barangay.rbi-updates.'.$action, $report), [
                'prepared_signature_data' => self::SIGNATURE, 'attested_signature_data' => self::SIGNATURE,
            ])->assertForbidden();
        }
        $this->assertSame([], Storage::allFiles('rbi-signatures'));
    }
}
