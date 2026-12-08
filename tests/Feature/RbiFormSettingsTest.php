<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\BarangayRbiUpdate;
use App\Models\RbiFormVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RbiFormSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_published_columns_follow_the_report_through_editing_and_exports(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]);
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => Barangay::firstOrFail()->id]);
        $settings = route('municipal.rbi-form.publish');
        $form = route('barangay.rbi-updates.residents', ['new' => 1]);
        $this->actingAs($admin)->get(route('municipal.rbi-form.index'))->assertOk()->assertSee('Add a column');
        $this->post($settings, ['version' => 0, 'action' => 'add', 'label' => 'Visit date', 'type' => 'date'])->assertSessionHasNoErrors();
        $key = RbiFormVersion::current()->extra_columns[0]['key'];
        $this->post($settings, ['version' => 1, 'action' => 'rename', 'key' => 'remarks', 'label' => 'Resident notes'])->assertSessionHasNoErrors();
        $this->actingAs($staff)->get($form)->assertOk()->assertSee('Visit date')->assertSee('Resident notes')
            ->assertSee('data-row-field="'.$key.'" type="date"', false);
        $data = ['form_section' => 'monthly', 'reporting_month' => '2026-10', 'form_version' => 2,
            'rows' => [['inhabitant_name' => 'Example Resident', $key => 'invalid']]];
        $this->post(route('barangay.rbi-updates.store'), $data)->assertSessionHasErrors('rows.0.'.$key);
        $data['rows'][0][$key] = '2026-10-12';
        $this->post(route('barangay.rbi-updates.store'), $data)->assertSessionHasNoErrors();
        $report = BarangayRbiUpdate::sole();
        $this->assertSame('2026-10-12', $report->rows[0][$key]);
        $this->assertSame('2026-10-12', $report->rbiFamilies->first()->members->first()->details[$key]);

        $this->actingAs($admin)->post($settings, ['version' => 2, 'action' => 'remove', 'key' => $key])->assertSessionHasNoErrors();
        $this->actingAs($staff)->get($form)->assertOk()->assertDontSee('Visit date');
        $this->get(route('barangay.rbi-updates.residents', ['edit' => $report->id]))->assertOk()->assertSee('Visit date')->assertSee('2026-10-12');
        $data['rows'][0][$key] = '2026-10-13';
        $this->put(route('barangay.rbi-updates.update', $report), $data)->assertSessionHasNoErrors();
        $this->get(route('rbi-updates.show', $report))->assertOk()->assertSee('Visit date')->assertSee('2026-10-13');
        $this->get(route('rbi-updates.export-pdf', $report))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        foreach (['excel' => 'xl/worksheets/sheet1.xml', 'word' => 'word/document.xml'] as $format => $entry) {
            $response = $this->get(route('rbi-updates.export-'.$format, $report))->assertOk();
            $path = tempnam(sys_get_temp_dir(), 'rbi-export-');
            try {
                file_put_contents($path, $format === 'word' ? $response->streamedContent() : $response->getContent());
                $zip = new \ZipArchive;
                $this->assertTrue($zip->open($path));
                $xml = $zip->getFromName($entry);
                $zip->close();
                $this->assertStringContainsString('Visit date', $xml);
                $this->assertStringContainsString('2026-10-13', $xml);
            } finally {
                unlink($path);
            }
        }
    }

    public function test_only_municipal_admins_can_publish_and_stale_edits_cannot_overwrite_changes(): void
    {
        $url = route('municipal.rbi-form.publish');
        $add = ['version' => 0, 'action' => 'add', 'type' => 'text', 'label' => 'Contact number'];
        foreach ([User::ROLE_RESIDENT, User::ROLE_BARANGAY] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get($url)->assertForbidden();
            $this->post($url, $add)->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]))->post($url, $add)->assertSessionHasNoErrors();
        $this->post($url, $add)->assertSessionHasErrors('version');
        $this->post($url, ['version' => 1, 'action' => 'remove', 'key' => 'first_name'])->assertSessionHasErrors('key');
        $this->assertDatabaseCount('rbi_form_versions', 1);
    }
}
