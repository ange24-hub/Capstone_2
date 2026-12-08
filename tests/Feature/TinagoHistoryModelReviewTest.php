<?php

namespace Tests\Feature;

use App\Models\{Barangay, BarangayRbiUpdate, User};
use App\Services\{TinagoHistoryModelReview, TinagoReportHistoryEvaluation};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TinagoHistoryModelReviewTest extends TestCase
{
    use RefreshDatabase;

    private function rows(): array
    {
        $counts = [0, 1, 7, 0, 3, 0, 1, 3, 0, 2, 4, 7, 0, 2, 0, 0, 11, 1];
        return array_map(fn ($count, $index) => [
            'month' => Carbon::createFromFormat('!Y-m', '2020-06')->addMonths($index)->format('Y-m'),
            'label' => Carbon::createFromFormat('!Y-m', '2020-06')->addMonths($index)->format('M Y'),
            'count' => $count, 'ambiguous' => false,
        ], $counts, array_keys($counts));
    }

    public function test_selection_and_all_forecasts_cannot_see_the_final_three_outcomes(): void
    {
        $service = new TinagoHistoryModelReview;
        $rows = $this->rows();
        $result = $service->evaluate($rows);
        $this->assertTrue($result['ready']);
        $this->assertSame('mean', $result['selected']['method']);
        $this->assertCount(12, $result['ranking']);
        $this->assertSame(7, $result['validation_origins']);
        $this->assertSame(21, $result['selected']['metrics']['evaluated_months']);
        $this->assertEquals([2, 2, 2], array_column($result['test_results'], 'predicted'));
        $this->assertEqualsWithDelta(4, $result['metrics']['mae'], 1e-9);
        $this->assertEqualsWithDelta(90.9090909091, $result['metrics']['mape'], 1e-9);
        $this->assertGreaterThan($result['wma_metrics']['mae'], $result['metrics']['mae']);
        $this->assertSame(1, $result['metrics']['zero_actual_months']);
        foreach ([15, 16, 17] as $index) $rows[$index]['count'] = 100 + $index;
        $changed = $service->evaluate(array_reverse($rows));
        $this->assertSame($result['ranking'], $changed['ranking']);
        foreach (['predicted', 'wma', 'baseline'] as $field) {
            $this->assertSame(array_column($result['test_results'], $field), array_column($changed['test_results'], $field));
        }
        $this->assertNotSame($result['metrics'], $changed['metrics']);
        $this->assertSame(array_column($result['wma_holdout']['test_results'], 'predicted'), array_column($changed['wma_holdout']['test_results'], 'predicted'));
        $this->assertNotSame($result['wma_holdout']['mape_score'], $changed['wma_holdout']['mape_score']);
        $this->assertSame(array_column($result['combination_holdout']['test_results'], 'predicted'), array_column($changed['combination_holdout']['test_results'], 'predicted'));
        $this->assertNotSame($result['combination_holdout']['metrics'], $changed['combination_holdout']['metrics']);
        $this->assertSame(array_column($result['seasonal_trial']['test_results'], 'predicted'), array_column($changed['seasonal_trial']['test_results'], 'predicted'));
        $this->assertSame($result['seasonal_trial']['validation_metrics'], $changed['seasonal_trial']['validation_metrics']);
        $this->assertNotSame($result['seasonal_trial']['metrics'], $changed['seasonal_trial']['metrics']);
        $this->assertFalse($result['verified_movement_accuracy']);
    }

    public function test_native_php_wma_holds_out_the_latest_three_months_and_keeps_original_results_separate(): void
    {
        $review = (new TinagoHistoryModelReview)->evaluate($this->rows());
        $test = $review['wma_holdout'];
        $this->assertSame('native_php', $test['runtime']);
        $this->assertSame('2020-06', $test['training_start']);
        $this->assertSame('2021-08', $test['training_end']);
        $this->assertSame(15, $test['training_months']);
        $this->assertSame(['2021-09', '2021-10', '2021-11'], array_column($test['test_results'], 'month'));
        $this->assertSame([0, 11, 1], array_column($test['test_results'], 'actual'));
        $this->assertSame([1, 2, 3, 4, 5, 6], $test['weights']);
        $this->assertEqualsWithDelta(1.9523809524, $test['test_results'][0]['predicted'], 1e-9);
        $this->assertEqualsWithDelta(1.7959183673, $test['test_results'][1]['predicted'], 1e-9);
        $this->assertEqualsWithDelta(1.5970197603, $test['test_results'][2]['predicted'], 1e-9);
        $this->assertEqualsWithDelta(3.9178274484, $test['metrics']['mae'], 1e-9);
        $this->assertEqualsWithDelta(71.6877227081, $test['metrics']['mape'], 1e-8);
        $this->assertEqualsWithDelta(28.3122772919, $test['mape_score'], 1e-8);
        $this->assertSame(2, $test['metrics']['mape_months']);
        $this->assertSame(1, $test['metrics']['zero_actual_months']);
        $this->assertCount(18, $test['chart']);
        $this->assertNull($test['chart'][14]['predicted']);
        $this->assertSame($test['test_results'][0]['predicted'], $test['chart'][15]['predicted']);
        $this->assertFalse($test['verified_movement_accuracy']);
    }

    public function test_seasonal_mean_is_the_selected_tinago_historical_method_with_fixed_training_only_weights(): void
    {
        $review = (new TinagoHistoryModelReview)->evaluate($this->rows());
        $test = $review['combination_holdout'];
        $this->assertSame('seasonal_mean', $test['method_key']);
        $this->assertTrue($test['selected_for_tinago']);
        $this->assertSame('native_php', $test['runtime']);
        $this->assertSame([1.0, 2.5, 1.0], array_column($test['test_results'], 'predicted'));
        $this->assertSame(['2021-09', '2021-10', '2021-11'], array_column($test['test_results'], 'month'));
        $this->assertEqualsWithDelta(38.6363636364, $test['metrics']['mape'], 1e-8);
        $this->assertEqualsWithDelta(61.3636363636, $test['mape_score'], 1e-8);
        $this->assertEqualsWithDelta(19 / 6, $test['metrics']['mae'], 1e-9);
        $this->assertSame(15, $test['training_months']);
        $this->assertCount(18, $test['chart']);
        $this->assertNull($test['chart'][14]['predicted']);
        $this->assertSame(1.0, $test['chart'][15]['predicted']);
        $this->assertFalse($test['verified_movement_accuracy']);
    }

    public function test_historical_score_is_unavailable_for_all_zero_test_counts_and_can_be_negative(): void
    {
        $rows = $this->rows();
        for ($index = 15; $index < 18; $index++) $rows[$index]['count'] = 0;
        $zero = (new TinagoHistoryModelReview)->evaluate($rows)['wma_holdout'];
        $this->assertNull($zero['mape_score']);
        $this->assertSame(3, $zero['metrics']['zero_actual_months']);
        $this->assertGreaterThan(0, $zero['metrics']['mae']);
        foreach ($rows as $index => &$row) $row['count'] = $index < 15 ? 100 : 1;
        unset($row);
        $poor = (new TinagoHistoryModelReview)->evaluate($rows)['wma_holdout'];
        $this->assertEqualsWithDelta(-9800, $poor['mape_score'], 1e-8);
    }

    public function test_seasonal_trial_uses_prior_year_months_without_replacing_the_selected_method(): void
    {
        $review = (new TinagoHistoryModelReview)->evaluate($this->rows());
        $trial = $review['seasonal_trial'];
        $this->assertEquals([0, 3, 0], array_column($trial['test_results'], 'predicted'));
        $this->assertSame(['2020-09', '2020-10', '2020-11'], array_column($trial['test_results'], 'reference_month'));
        $this->assertEqualsWithDelta(3, $trial['metrics']['mae'], 1e-9);
        $this->assertEqualsWithDelta(sqrt(65 / 3), $trial['metrics']['rmse'], 1e-9);
        $this->assertEqualsWithDelta(86.3636363636, $trial['metrics']['mape'], 1e-9);
        $this->assertSame(1, $trial['metrics']['zero_actual_months']);
        $this->assertSame(1, $trial['validation_origins']);
        $this->assertSame(3, $trial['validation_metrics']['evaluated_months']);
        $this->assertEqualsWithDelta(8 / 3, $trial['validation_metrics']['mae'], 1e-9);
        $this->assertEqualsWithDelta(5 / 3, $trial['comparison_validation_metrics']['mae'], 1e-9);
        $this->assertFalse($trial['promoted']);
        $this->assertSame('mean', $review['selected']['method']);
        $this->assertCount(18, $trial['chart']);
        $this->assertNull($trial['chart'][14]['predicted']);
        $this->assertSame(0.0, $trial['chart'][15]['predicted']);
    }

    public function test_unknown_or_conflicting_periods_block_the_extended_review(): void
    {
        $rows = $this->rows();
        foreach (['gap', 'null', 'duplicate', 'ambiguous'] as $case) {
            $changed = $rows;
            if ($case === 'gap') unset($changed[2]);
            if ($case === 'null') $changed[2]['count'] = null;
            if ($case === 'duplicate') $changed[] = $changed[2];
            if ($case === 'ambiguous') $changed[2]['ambiguous'] = true;
            $this->assertFalse((new TinagoHistoryModelReview)->evaluate($changed)['ready']);
        }
    }

    public function test_confirmed_zeros_are_scoped_do_not_write_fake_reports_and_do_not_override_conflicts(): void
    {
        $this->travelTo(Carbon::parse('2026-11-09'));
        $area = Barangay::where('name', 'Tinago')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]);
        foreach ($this->rows() as $row) {
            if (in_array($row['month'], TinagoHistoryModelReview::CONFIRMED_ZEROS, true)) continue;
            $entries = [];
            for ($i = 0; $i < $row['count']; $i++) $entries[] = [
                'first_name' => 'Resident-'.$row['month'].'-'.$i, 'last_name' => 'Fixture', 'birth_date' => '1990-01-01'];
            BarangayRbiUpdate::create(['barangay_user_id' => $staff->id, 'barangay_name' => $area->name,
                'reporting_month' => $row['month'].'-01', 'status' => 'draft', 'rows' => $entries]);
        }
        $before = BarangayRbiUpdate::orderBy('id')->get()->map->getAttributes()->all();
        $service = app(TinagoReportHistoryEvaluation::class);
        $result = $service->forBarangay($area);
        $this->assertTrue($result['ready']);
        $this->assertTrue($result['review']['ready']);
        $this->assertEqualsWithDelta(43.4888241011, $result['metrics']['mape'], 1e-8);
        $zeroRows = collect($result['review']['rows'])->whereIn('month', TinagoHistoryModelReview::CONFIRMED_ZEROS);
        $this->assertSame([0, 0], $zeroRows->pluck('count')->all());
        $this->assertSame(['user_confirmed_zero', 'user_confirmed_zero'], $zeroRows->pluck('count_source')->all());
        $this->assertSame($before, BarangayRbiUpdate::orderBy('id')->get()->map->getAttributes()->all());
        $this->actingAs($staff)->get(route('prediction.migration'))->assertOk()
            ->assertSee('Migration records')->assertDontSee('Seasonal + Mean vs WMA')
            ->assertDontSee('100 − MAPE score')->assertDontSee('Original May–Jul 2021 result');
        $conflict = BarangayRbiUpdate::create(['barangay_user_id' => $staff->id, 'barangay_name' => $area->name,
            'reporting_month' => '2021-08-01', 'status' => 'draft',
            'rows' => [['first_name' => 'Conflict', 'last_name' => 'Fixture', 'birth_date' => '1990-01-01']]]);
        $this->assertFalse($service->forBarangay($area)['review']['ready']);
        $conflict->delete();
        $this->assertSame(1, BarangayRbiUpdate::whereDate('reporting_month', '2020-10-01')->delete());
        $this->assertFalse($service->forBarangay($area)['review']['ready']);
    }
}
