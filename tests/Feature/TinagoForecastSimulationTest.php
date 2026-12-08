<?php

namespace Tests\Feature;

use App\Models\{Barangay, BarangayRbiUpdate, ForecastLog, MigrationLog, NewInhabitant, User};
use App\Services\{TinagoForecastSimulation, TinagoReportHistoryEvaluation};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TinagoForecastSimulationTest extends TestCase
{
    use RefreshDatabase;

    public function test_generated_history_is_repeatable_and_explicitly_not_verified(): void
    {
        $simulation = (new TinagoForecastSimulation)->build();
        $this->assertSame($simulation, (new TinagoForecastSimulation)->build());
        $this->assertSame('simulated', $simulation['source']);
        $this->assertFalse($simulation['affects_real_accuracy']);
        $this->assertFalse($simulation['verified_movement_accuracy']);
        $this->assertCount(18, $simulation['rows']);
        $this->assertSame('2020-06', $simulation['rows'][0]['month']);
        $this->assertSame('2021-11', $simulation['rows'][17]['month']);
        $this->assertCount(15, array_filter($simulation['rows'], fn ($row) => $row['partition'] === 'training'));
        foreach ($simulation['rows'] as $row) {
            $this->assertSame('simulated', $row['source']);
            $this->assertFalse($row['verified']);
            $this->assertGreaterThanOrEqual(8, $row['count']);
            $this->assertLessThanOrEqual(12, $row['count']);
        }
    }

    public function test_simulation_never_creates_reports_or_eligible_actuals(): void
    {
        $area = Barangay::where('name', 'Tinago')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]);
        $before = app(TinagoReportHistoryEvaluation::class)->forBarangay($area);
        $this->actingAs($staff)->get(route('prediction.migration'))->assertOk()
            ->assertSee('Migration records')->assertDontSee('Simulated history')
            ->assertDontSee('Generated example, not actual Tinago reports.');
        $after = app(TinagoReportHistoryEvaluation::class)->forBarangay($area);
        $this->assertSame($before['source_sha256'], $after['source_sha256']);
        $this->assertSame($before['review']['ready'], $after['review']['ready']);
        $this->assertFalse($after['review']['ready']);
        $this->assertDatabaseCount('barangay_rbi_updates', 0);
        $this->assertSame(0, NewInhabitant::count());
        $this->assertSame(0, ForecastLog::count());
        $this->assertSame(0, MigrationLog::count());
    }

    public function test_reducing_generated_test_entries_updates_the_scenario_without_changing_predictions(): void
    {
        $simulation = new TinagoForecastSimulation;
        $base = $simulation->build();
        $saved = array_map(fn ($row) => ['month' => $row['month'],
            'count' => $row['count'] - ($row['partition'] === 'test' ? 1 : 0)], $base['rows']);
        $edited = $simulation->build($saved);
        $this->assertSame(['2021-09', '2021-10', '2021-11'], $edited['edited_months']);
        $this->assertSame(array_slice($base['rows'], 0, 15), array_slice($edited['rows'], 0, 15));
        $this->assertSame([10, 8, 10], array_column($edited['test_results'], 'actual'));
        $this->assertSame(array_column($base['test_results'], 'predicted'), array_column($edited['test_results'], 'predicted'));
        $this->assertNotSame($base['metrics']['mape'], $edited['metrics']['mape']);
        $this->assertFalse($edited['affects_real_accuracy']);
    }
}
