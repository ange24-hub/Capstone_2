<?php

namespace Tests\Feature;

use App\Models\{Barangay, Household, Inhabitant, PopulationReportSubmission, PopulationReportTemplate, RbiFormVersion, RbiWorkbookTemplate, ResidentConcern, User};
use App\Services\{AssistantDataQuestions, PopulationReportPeriod};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssistantDataQuestionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['assistant_ai.enabled' => true]);
        Http::preventStrayRequests();
    }

    private function account(string $role, string $barangay = 'Looc'): User
    {
        return User::factory()->create(['role' => $role, 'barangay_id' => Barangay::where('name', $barangay)->firstOrFail()->id]);
    }

    private function ask(User $user, string $question, string $id, string $language, string $mode = 'database_summary'): string
    {
        return $this->actingAs($user)->postJson(route('assistant.chat'), ['message' => $question, 'language' => 'auto'])
            ->assertOk()->assertJsonPath('data_question', $id)->assertJsonPath('language', $language)
            ->assertJsonPath('mode', $mode)->json('reply');
    }

    public function test_registry_answers_use_current_active_records_and_distinguish_missing_sector_data(): void
    {
        $staff = $this->account(User::ROLE_BARANGAY);
        $other = $this->account(User::ROLE_BARANGAY, 'Canlupao');
        $house = Household::create(['barangay_id' => $staff->barangay_id, 'household_number' => '1']);
        $fields = ['barangay_id' => $staff->barangay_id, 'household_id' => $house->id,
            'first_name' => 'Test', 'last_name' => 'Resident', 'sex' => 'Female', 'status' => Inhabitant::STATUS_ACTIVE];
        Inhabitant::create($fields + ['family_number' => '1', 'birth_date' => '1990-01-01', 'remarks' => 'Solo Parent', 'occupation' => 'OFW']);
        $missing = Inhabitant::create($fields);
        Inhabitant::create(['status' => Inhabitant::STATUS_INACTIVE, 'remarks' => 'Solo Parent OFW'] + $fields);
        $this->assertStringContainsString('no encoded', $this->ask($other, 'How many OFWs?', 'ofw', 'en'));
        $otherHouse = Household::create(['barangay_id' => $other->barangay_id, 'household_number' => '2']);
        Inhabitant::create(['barangay_id' => $other->barangay_id, 'household_id' => $otherHouse->id] + $fields);
        foreach ([
            ['How many resident records lack a valid birth date?', 'birth', 'en', 'birth date: 1'],
            ['Pila ka residente ang walay balidong petsa sa pagkatawo?', 'birth', 'ceb', 'pagkatawo: 1'],
            ['How many resident records have no family number?', 'family', 'en', 'family number: 1'],
            ['Pila ka residente ang walay family number?', 'family', 'ceb', 'pamilya: 1'],
            ['How many residents are recorded as solo parents?', 'solo', 'en', 'Solo Parents: 1'],
            ['Pila ka solo parent sa Barangay Looc?', 'solo', 'ceb', 'Mga solo parent: 1'],
            ['How many residents are recorded as OFWs?', 'ofw', 'en', '(OFWs): 1'],
            ['Pila ka OFW ang natala?', 'ofw', 'ceb', 'Mga OFW: 1'],
            ['Pila ka OFW sa among barangay?', 'ofw', 'ceb', 'Mga OFW: 1'],
        ] as [$question, $id, $language, $expected]) {
            $this->assertStringContainsString($expected, $this->ask($staff, $question, $id, $language));
        }
        $missing->update(['birth_date' => '2000-01-01']);
        $this->assertStringContainsString('birth date: 0', $this->ask($staff, 'How many resident records lack a valid birth date?', 'birth', 'en'));
        $this->assertStringContainsString('Wala pay basihan', $this->ask($other, 'Pila ka OFW?', 'ofw', 'ceb'));
        $this->assertStringContainsString('sakop sa imong account', $this->ask($staff, 'Pila ka OFW sa Canlupao?', 'ofw', 'ceb', 'system_guidance'));
        $this->assertStringContainsString('additional filter', $this->ask($staff, 'How many OFWs last year?', 'ofw', 'en', 'system_guidance'));
        $municipal = $this->account(User::ROLE_MUNICIPAL_LGU);
        $this->assertStringContainsString('actual count is unknown', $this->ask($municipal, 'How many OFWs in Canlupao?', 'ofw', 'en'));
        $this->assertStringContainsString('Tomas Oppus', $this->ask($municipal, 'How many OFWs?', 'ofw', 'en'));
        $staff->update(['approval_status' => User::APPROVAL_PENDING]);
        $this->assertSame([], AssistantDataQuestions::questions($staff));
        $this->assertStringContainsString('access', $this->ask($staff, 'How many OFWs?', 'ofw', 'en', 'system_guidance'));
        Http::assertNothingSent();
    }

    public function test_resident_counts_only_include_own_concerns_in_the_exact_status(): void
    {
        $owner = $this->account(User::ROLE_RESIDENT);
        $neighbor = $this->account(User::ROLE_RESIDENT);
        foreach ([[$owner, 'under_review'], [$owner, 'resolved'], [$owner, 'closed'], [$neighbor, 'under_review'], [$neighbor, 'resolved']] as [$resident, $status]) {
            ResidentConcern::create(['resident_id' => $resident->id, 'barangay_id' => $resident->barangay_id, 'status' => $status,
                'reference' => (string) Str::uuid(), 'title' => 'Private', 'description' => 'Private details', 'category' => 'services']);
        }
        $this->assertStringContainsString('under review: 1', $this->ask($owner, 'How many of my concerns are under review?', 'review', 'en'));
        $this->assertStringContainsString('gisusi pa: 1', $this->ask($owner, 'Pila sa akong mga concern ang gisusi pa?', 'review', 'ceb'));
        $this->assertStringContainsString('resolved: 1', $this->ask($owner, 'How many of my concerns are marked resolved?', 'resolved', 'en'));
        $this->assertStringContainsString('nasulbad: 1', $this->ask($owner, 'Pila sa akong mga concern ang gimarkahang nasulbad?', 'resolved', 'ceb'));
        $this->assertStringContainsString('access', $this->ask($owner, 'How many OFWs?', 'ofw', 'en', 'system_guidance'));
        $this->assertNotContains('How many residents are recorded as OFWs?', AssistantDataQuestions::questions($owner));
        Http::assertNothingSent();
    }

    public function test_submission_answers_count_each_barangay_once_in_the_current_period(): void
    {
        $staff = $this->account(User::ROLE_BARANGAY);
        $other = $this->account(User::ROLE_BARANGAY, 'Canlupao');
        $municipal = $this->account(User::ROLE_MUNICIPAL_LGU);
        $period = PopulationReportPeriod::current();
        foreach ([[$staff, $period, ['monitoring' => []]], [$staff, $period, ['monitoring' => []]],
            [$other, $period, ['kind' => 'historical_population_photo']], [$other, ['report_year' => $period['report_year'] - 1] + $period, ['monitoring' => []]]] as [$user, $when, $snapshot]) {
            $key = (string) Str::uuid();
            PopulationReportSubmission::create($when + ['barangay_id' => $user->barangay_id, 'barangay_name' => $user->barangay->name,
                'submitted_by' => $user->id, 'submitted_by_name' => 'Test', 'total_records' => 0, 'submission_key' => $key, 'snapshot' => $snapshot,
                'snapshot_hash' => hash('sha256', $key), 'content_hash' => hash('sha256', $key), 'submitted_at' => now()]);
        }
        $this->assertStringContainsString('population report: 1', $this->ask($municipal, 'How many barangays have submitted population reports this semester?', 'received', 'en'));
        $this->assertStringContainsString('1 ka barangay', $this->ask($municipal, 'Pila ka barangay ang nakasumite og population report karong semestera?', 'received', 'ceb'));
        $this->assertStringContainsString('Reference POP-', $this->ask($staff, 'Has our barangay submitted its population report this semester?', 'submitted', 'en'));
        $this->assertStringContainsString('Wala pay natala', $this->ask($other, 'Nakasumite na ba ang among barangay sa population report karong semestera?', 'submitted', 'ceb'));
        Http::assertNothingSent();
    }

    public function test_published_templates_are_read_independently_each_time(): void
    {
        $user = $this->account(User::ROLE_MUNICIPAL_LGU);
        $population = 'Which Excel template is active for the population summary?';
        $rbi = 'Unsang Excel template ang gigamit karon para sa monthly RBI?';
        $this->assertStringContainsString('Built-in layout', $this->ask($user, $population, 'population_template', 'en'));
        PopulationReportTemplate::publish('summary', 0, 'Form C revised', 'template', []);
        $this->assertStringContainsString('Form C revised', $this->ask($user, 'Unsang Excel template ang gigamit karon para sa population summary?', 'population_template', 'ceb'));
        $this->assertStringContainsString('Orihinal nga layout', $this->ask($user, $rbi, 'rbi_template', 'ceb'));
        $template = RbiWorkbookTemplate::create(['name' => 'Monthly revised', 'workbook' => base64_encode('template'), 'mapping' => []]);
        RbiFormVersion::current()->publishRevision([], [], $template->id);
        $this->assertStringContainsString('Monthly revised', $this->ask($user, 'Which Excel template is active for monthly RBI reports?', 'rbi_template', 'en'));
        $this->assertStringContainsString('Monthly revised', $this->ask($user, $rbi, 'rbi_template', 'ceb'));
        Http::assertNothingSent();
    }
}
