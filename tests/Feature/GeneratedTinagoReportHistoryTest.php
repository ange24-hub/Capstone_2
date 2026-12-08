<?php

namespace Tests\Feature;

use App\Models\{Barangay, BarangayRbiUpdate, ForecastLog, MigrationLog, NewInhabitant, User};
use App\Services\{GeneratedTinagoReportHistory, TinagoForecastSimulation, TinagoReportHistoryEvaluation};
use App\Support\HouseholdRbi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GeneratedTinagoReportHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_saving_is_idempotent_preserves_actuals_and_uses_form_fields(): void
    {
        $area = Barangay::where('name', 'Tinago')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]);
        BarangayRbiUpdate::create(['barangay_user_id' => $staff->id, 'barangay_name' => 'Tinago',
            'reporting_month' => '2021-11-01', 'status' => 'draft', 'rows' => [
                ['first_name' => 'Actual', 'last_name' => 'Source', 'birth_date' => '1990-01-01'],
            ], 'deceased_rows' => []]);
        $before = app(TinagoReportHistoryEvaluation::class)->forBarangay($area);
        $actuals = BarangayRbiUpdate::all()->toArray();
        $service = app(GeneratedTinagoReportHistory::class);
        $saved = $service->save($area);
        $this->assertSame($saved, $service->save($area));
        $this->assertSame($saved, (new GeneratedTinagoReportHistory)->reports($area));
        $this->assertCount(18, $saved);
        $this->assertSame(array_column((new TinagoForecastSimulation)->build()['rows'], 'count'), array_column($saved, 'count'));
        foreach ($saved as $report) {
            $this->assertSame('generated', $report['source']);
            $this->assertFalse($report['affects_real_accuracy']);
            $this->assertFalse($service->form($report)->exists);
            $this->assertCount($report['count'], $report['report']['rows']);
            foreach ($report['report']['rows'] as $row) {
                $this->assertEmpty(array_diff(array_keys(HouseholdRbi::fields()), array_keys($row)));
                $this->assertSame('', $row['birth_date']);
                $this->assertStringContainsString('Generated', $row['first_name']);
            }
        }
        $this->assertSame($actuals, BarangayRbiUpdate::all()->toArray());
        $after = app(TinagoReportHistoryEvaluation::class)->forBarangay($area);
        $this->assertSame($before, $after);
        $this->assertSame(0, NewInhabitant::count());
        $this->assertSame(0, MigrationLog::count());
        $this->assertSame(0, ForecastLog::count());
    }

    public function test_saved_forms_are_visible_in_history_and_reuse_the_rbi_format(): void
    {
        $area = Barangay::where('name', 'Tinago')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]);
        app(GeneratedTinagoReportHistory::class)->save($area);
        $url = route('rbi.generated-history.show', [$area, '2021-11']);
        $this->actingAs($staff)->get(route('barangay.rbi-updates.history'))->assertOk()
            ->assertSee('Generated history')->assertSee($url, false);
        $this->get($url)->assertOk()->assertSee('Not an official report.')
            ->assertSee('Generated history — not an official report')
            ->assertSee('RECORD OF BARANGAY INHABITANTS BY HOUSEHOLD')
            ->assertSee('Generated entry 1')->assertSee('Print form')
            ->assertDontSee('Certified Correct:')->assertDontSee('Add to Registry')
            ->assertDontSee('Download Consolidated PDF');
        $admin = User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]);
        $this->actingAs($admin)->get(route('municipal.prediction-history', $area))->assertOk()
            ->assertSee($url, false);
        $this->get($url)->assertOk();
    }

    public function test_other_barangays_residents_and_unapproved_admins_cannot_view_generated_forms(): void
    {
        $area = Barangay::where('name', 'Tinago')->firstOrFail();
        $other = Barangay::where('id', '!=', $area->id)->firstOrFail();
        $service = app(GeneratedTinagoReportHistory::class);
        $service->save($area);
        $this->assertSame([], $service->reports($other));
        $url = route('rbi.generated-history.show', [$area, '2021-11']);
        $this->get($url)->assertRedirect(route('login'));
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $other->id]);
        $this->actingAs($staff)->get($url)->assertForbidden();
        $resident = User::factory()->create(['role' => User::ROLE_RESIDENT, 'barangay_id' => $area->id]);
        $this->actingAs($resident)->get($url)->assertForbidden();
        $admin = User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]);
        $this->actingAs($admin)->get(route('rbi.generated-history.show', [$other, '2021-11']))->assertNotFound();
        $this->get(route('rbi.generated-history.show', [$area, '2022-01']))->assertNotFound();
        $admin->update(['approval_status' => User::APPROVAL_PENDING]);
        $this->get($url)->assertForbidden();
    }
}
