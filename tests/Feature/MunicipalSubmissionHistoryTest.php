<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\BarangayRbiUpdate;
use App\Models\PopulationReportSubmission;
use App\Models\RegistryReportSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MunicipalSubmissionHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_filter_all_received_reports_by_barangay_and_local_submission_period(): void
    {
        $looc = Barangay::where('name', 'Looc')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $looc->id]);
        $admin = User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]);
        $receivedAt = '2026-12-31 16:00:00'; // Midnight on January 1 in the Philippines.
        $rbiData = ['barangay_user_id' => $staff->id, 'barangay_name' => $looc->name, 'reporting_month' => '2026-11-01'];
        $report = BarangayRbiUpdate::create($rbiData + ['status' => 'submitted', 'submitted_at' => $receivedAt]);
        $draft = BarangayRbiUpdate::create($rbiData + ['status' => 'draft']);
        $other = BarangayRbiUpdate::create(array_replace($rbiData, ['barangay_name' => 'Hugpa', 'status' => 'submitted', 'submitted_at' => $receivedAt]));
        $populationData = ['barangay_id' => $looc->id, 'barangay_name' => $looc->name, 'submitted_by_name' => $staff->name,
            'report_year' => 2026, 'semester' => 2, 'total_records' => 0, 'snapshot_hash' => str_repeat('a', 64),
            'submitted_at' => '2027-02-05 03:00:00'];
        $population = PopulationReportSubmission::create($populationData + ['submission_key' => Str::uuid(),
            'content_hash' => str_repeat('b', 64), 'snapshot' => ['monitoring' => ['year' => 2026]]]);
        $archive = PopulationReportSubmission::create($populationData + ['submission_key' => Str::uuid(),
            'content_hash' => str_repeat('c', 64), 'snapshot' => ['kind' => 'historical_population_photo']]);
        $registry = RegistryReportSubmission::create(['barangay_id' => $looc->id, 'barangay_name' => $looc->name,
            'submitted_by' => $staff->id, 'scope' => 'registered', 'as_of' => '2026-12-31',
            'submitted_at' => '2026-12-31 15:59:59', 'record_count' => 0, 'snapshot' => [], 'snapshot_hash' => str_repeat('d', 64)]);

        $url = route('municipal.submission-history');
        $this->actingAs($staff)->get($url)->assertForbidden();
        $this->actingAs($admin)->get($url)->assertOk()
            ->assertViewHas('submissions', fn ($page) => $page->total() === 4)
            ->assertSee(route('municipal.registry-submissions.show', $registry))
            ->assertDontSee('href="'.route('rbi-updates.show', $draft).'"', false)
            ->assertDontSee('href="'.route('reports.population.submissions.show', $archive).'"', false);
        $this->get($url.'?barangay=Looc&year=2027')->assertOk()
            ->assertSeeInOrder(['Population report #'.$population->id, 'Monthly RBI #'.$report->id])
            ->assertDontSee('Monthly RBI #'.$other->id)->assertDontSee('Registry snapshot #'.$registry->id);
        $this->get($url.'?barangay=Looc&year=2027&month=1')->assertOk()
            ->assertViewHas('submissions', fn ($page) => $page->total() === 1)
            ->assertSee('November 2026')->assertSee('Jan 1, 2027');
        $this->get($url.'?barangay=Looc&year=2027&month=3')->assertOk()->assertSee('No submissions found');
        foreach ([
            ['rbi', 'Monthly RBI', route('rbi-updates.show', $report)],
            ['population', 'Population report', route('reports.population.submissions.show', $population)],
            ['registry', 'Registry snapshot', route('municipal.registry-submissions.show', $registry)],
        ] as [$kind, $label, $detailUrl]) {
            $this->get($url.'?barangay=Looc&report_type='.$kind)->assertOk()
                ->assertViewHas('submissions', fn ($page) => $page->total() === 1 && $page->first()->kind === $kind)
                ->assertSee('href="'.$detailUrl.'" aria-label="View '.$label.' #', false)
                ->assertSee('>View</a>', false);
        }
        $this->get($url.'?report_type=unknown')->assertSessionHasErrors('report_type');
    }
}
