<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Household;
use App\Models\Inhabitant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class RegistryPrintTest extends TestCase
{
    use RefreshDatabase;

    public function test_registry_print_scopes_include_all_matching_residents_and_preserve_the_original_table(): void
    {
        $barangay = Barangay::where('name', 'Looc')->firstOrFail();
        $other = Barangay::where('name', 'Hugpa')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $barangay->id]);
        $household = Household::create(['barangay_id' => $barangay->id, 'household_number' => 'HH-01']);

        foreach (range(1, 27) as $number) {
            $this->resident($barangay, $household, 'Here'.str_pad((string) $number, 2, '0', STR_PAD_LEFT), Inhabitant::RESIDENCE_HERE);
        }
        $this->resident($barangay, $household, 'ElsewherePerson', Inhabitant::RESIDENCE_ELSEWHERE);
        $this->resident($barangay, $household, 'UnconfirmedPerson', Inhabitant::RESIDENCE_UNCONFIRMED);
        $this->resident($barangay, $household, 'MovedPerson', Inhabitant::RESIDENCE_HERE, Inhabitant::STATUS_MIGRATED_OUT);
        $otherHousehold = Household::create(['barangay_id' => $other->id, 'household_number' => 'OTHER']);
        $this->resident($other, $otherHousehold, 'OtherBarangayPerson', Inhabitant::RESIDENCE_HERE);

        $this->actingAs($staff)->get(route('barangay.registry.active'))->assertOk()
            ->assertSee('Consolidated household records')->assertSee('Download Consolidated Excel')
            ->assertDontSee('View all RBI columns');

        $consolidated = $this->get(route('barangay.registry.print', ['scope' => 'consolidated']))->assertOk();
        $consolidated->assertSee('Here27')->assertSee('ElsewherePerson')->assertSee('UnconfirmedPerson')
            ->assertDontSee('MovedPerson')->assertDontSee('OtherBarangayPerson')
            ->assertDontSee('RESIDENT<br>NO.', false)->assertSee('size: 13in 8.5in')
            ->assertSee('Download Excel');

        $registered = $this->get(route('barangay.registry.print', ['scope' => 'registered']))->assertOk();
        $registered->assertSee('Here27')->assertDontSee('ElsewherePerson')->assertDontSee('UnconfirmedPerson');

        $elsewhere = $this->get(route('barangay.registry.print', ['scope' => 'living_elsewhere']))->assertOk();
        $elsewhere->assertSee('ElsewherePerson')->assertDontSee('Here01')->assertDontSee('UnconfirmedPerson');

        $unconfirmed = $this->get(route('barangay.registry.print', ['scope' => 'unconfirmed']))->assertOk();
        $unconfirmed->assertSee('UnconfirmedPerson')->assertDontSee('Here01')->assertDontSee('ElsewherePerson');

        foreach ([
            Inhabitant::RESIDENCE_HERE => 'registered',
            Inhabitant::RESIDENCE_UNCONFIRMED => 'unconfirmed',
        ] as $residenceScope => $reportScope) {
            $this->get(route('barangay.residence.index', ['scope' => $residenceScope]))->assertOk()
                ->assertSee('Download Excel')
                ->assertSee(route('barangay.registry.download', ['scope' => $reportScope]), false)
                ->assertDontSee('Download CSV');
        }
        $this->get(route('barangay.residence.index', ['scope' => Inhabitant::RESIDENCE_ELSEWHERE]))
            ->assertRedirect(route('barangay.registry.moved-out'));

        $unconfirmedSheet = $this->worksheet($this->get(route('barangay.registry.download', ['scope' => 'unconfirmed']))->assertOk()->getContent());
        $this->assertStringContainsString('UnconfirmedPerson', $unconfirmedSheet);
        $this->assertStringContainsString('ref="C9:F9"', $unconfirmedSheet);
        $this->assertStringNotContainsString('Here01', $unconfirmedSheet);

        $this->get(route('reports.population'))->assertOk()->assertDontSee('Consolidated RBI registry');
    }

    public function test_excel_download_matches_the_printed_registry_and_uses_supported_landscape_paper(): void
    {
        $barangay = Barangay::where('name', 'Looc')->firstOrFail();
        $other = Barangay::where('name', 'Hugpa')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $barangay->id]);
        $household = Household::create(['barangay_id' => $barangay->id, 'household_number' => '001']);
        $otherHousehold = Household::create(['barangay_id' => $other->id, 'household_number' => '002']);
        $this->resident($barangay, $household, 'HerePerson', Inhabitant::RESIDENCE_HERE);
        $this->resident($barangay, $household, 'ElsewherePerson', Inhabitant::RESIDENCE_ELSEWHERE);
        $this->resident($barangay, $household, 'MovedPerson', Inhabitant::RESIDENCE_HERE, Inhabitant::STATUS_MIGRATED_OUT);
        $this->resident($other, $otherHousehold, 'OtherBarangayPerson', Inhabitant::RESIDENCE_HERE);

        $response = $this->actingAs($staff)->get(route('barangay.registry.download', ['scope' => 'consolidated']))->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition'));

        $path = tempnam(sys_get_temp_dir(), 'registry-test-');
        $this->assertNotFalse($path);
        try {
            file_put_contents($path, $response->getContent());
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path) === true);
            try {
                $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
                $this->assertIsString($sheet);
                $sheetXml = simplexml_load_string($sheet);
                $this->assertInstanceOf(\SimpleXMLElement::class, $sheetXml);
                $sheetXml->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $this->assertInstanceOf(\SimpleXMLElement::class, simplexml_load_string($zip->getFromName('xl/styles.xml')));
                $workbook = simplexml_load_string($zip->getFromName('xl/workbook.xml'));
                $workbook->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $this->assertSame("'Resident Registry'!\$9:\$10", (string) $workbook->xpath('s:definedNames/s:definedName[@name="_xlnm.Print_Titles"]')[0]);
                $this->assertStringContainsString('CONSOLIDATED HOUSEHOLD RECORD OF BARANGAY INHABITANTS (RBI)', $sheet);
                $this->assertSame('A. REGION: VIII', (string) $sheetXml->xpath('s:sheetData/s:row/s:c[@r="A3"]/s:is/s:t')[0]);
                $this->assertSame('D. BARANGAY: LOOC', (string) $sheetXml->xpath('s:sheetData/s:row/s:c[@r="A6"]/s:is/s:t')[0]);
                $this->assertStringContainsString('E. HOUSEHOLD NO.:', $sheet);
                $this->assertStringContainsString('DATE ACCOMPLISHED:', $sheet);
                $this->assertStringContainsString('HOUSEHOLDS: 1', $sheet);
                $this->assertStringContainsString('RESIDENTS: 2', $sheet);
                $this->assertStringContainsString('RELATIONSHIP TO HH HEAD', $sheet);
                $this->assertStringContainsString('ref="C9:F9"', $sheet);
                $this->assertStringContainsString('r="R11"', $sheet);
                $this->assertSame(18, preg_match_all('/<c r="[A-R]11"/', $sheet));
                $this->assertStringContainsString('paperSize="5" orientation="landscape"', $sheet);
                $this->assertStringContainsString('HerePerson', $sheet);
                $this->assertStringContainsString('ElsewherePerson', $sheet);
                $this->assertStringNotContainsString('MovedPerson', $sheet);
                $this->assertStringNotContainsString('OtherBarangayPerson', $sheet);
            } finally {
                $zip->close();
            }
        } finally {
            unlink($path);
        }

        $registered = $this->get(route('barangay.registry.download', ['scope' => 'registered']))->assertOk()->getContent();
        $this->assertStringContainsString('HerePerson', $this->worksheet($registered));
        $this->assertStringNotContainsString('ElsewherePerson', $this->worksheet($registered));
        $elsewhere = $this->get(route('barangay.registry.download', ['scope' => 'living_elsewhere']))->assertOk()->getContent();
        $this->assertStringContainsString('ElsewherePerson', $this->worksheet($elsewhere));
        $this->assertStringNotContainsString('HerePerson', $this->worksheet($elsewhere));
    }

    public function test_invalid_scope_and_non_staff_users_cannot_print_the_registry(): void
    {
        $barangay = Barangay::where('name', 'Looc')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $barangay->id]);
        $resident = User::factory()->create(['role' => User::ROLE_RESIDENT, 'barangay_id' => $barangay->id]);

        $this->actingAs($staff)->get(route('barangay.registry.print', ['scope' => 'invalid']))->assertStatus(302);
        $this->actingAs($resident)->get(route('barangay.registry.print'))->assertForbidden();
        $this->actingAs($staff)->get(route('barangay.registry.download', ['scope' => 'invalid']))->assertStatus(302);
        $this->actingAs($resident)->get(route('barangay.registry.download'))->assertForbidden();
    }

    public function test_long_registry_values_wrap_in_the_view_and_have_room_in_every_excel_scope(): void
    {
        $barangay = Barangay::where('name', 'Punong')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $barangay->id]);
        $household = Household::create(['barangay_id' => $barangay->id, 'household_number' => '001']);
        $name = 'Maria Christina Alexandra Delos Santos';
        $remark = "Registered with family in Southern Leyte.\nCurrently residing in Cebu City for employment.\nResidence confirmed by the barangay secretary.";
        $this->resident($barangay, $household, $name, Inhabitant::RESIDENCE_HERE);
        Inhabitant::where('household_id', $household->id)->update(['remarks' => $remark]);
        $this->resident($barangay, $household, 'Short', Inhabitant::RESIDENCE_HERE);
        $view = $this->actingAs($staff)->get(route('barangay.registry.active'))->assertOk();
        $view->assertSee('<span class="registry-cell-value">'.$name.'</span>', false)
            ->assertSee('registry-document-table')->assertSee('Edit '.$name.' Example in Resident Registry');
        foreach (['consolidated', 'registered'] as $scope) {
            $sheet = $this->worksheet($this->get(route('barangay.registry.download', ['scope' => $scope]))->assertOk()->getContent());
            $xml = simplexml_load_string($sheet);
            $xml->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $longHeight = (int) $xml->xpath('s:sheetData/s:row[@r="11"]')[0]['ht'];
            $shortHeight = (int) $xml->xpath('s:sheetData/s:row[@r="12"]')[0]['ht'];
            $this->assertLessThanOrEqual(22, $shortHeight);
            $this->assertGreaterThan($shortHeight * 3, $longHeight);
            $this->assertSame($remark, (string) $xml->xpath('s:sheetData/s:row/s:c[@r="Q11"]/s:is/s:t')[0]);
            $this->assertSame('001', (string) $xml->xpath('s:sheetData/s:row/s:c[@r="A11"]/s:is/s:t')[0]);
        }
    }

    public function test_report_household_total_counts_unique_recorded_households_across_all_pages_and_scopes(): void
    {
        $barangay = Barangay::where('name', 'Canlupao')->firstOrFail();
        $other = Barangay::where('name', 'Hugpa')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $barangay->id]);
        $household = Household::create(['barangay_id' => $barangay->id, 'household_number' => '001']);
        for ($i = 1; $i <= 27; $i++) {
            $this->resident($barangay, $household, 'Member'.$i, Inhabitant::RESIDENCE_HERE);
        }
        $second = Household::create(['barangay_id' => $barangay->id, 'household_number' => '002']);
        $this->resident($barangay, $second, 'SecondHousehold', Inhabitant::RESIDENCE_ELSEWHERE);
        foreach (['Not recorded', ' ', 'archived', 'departed'] as $number) {
            $excluded = Household::create(['barangay_id' => $barangay->id, 'household_number' => $number]);
            $status = match ($number) {
                'archived' => Inhabitant::STATUS_INACTIVE,
                'departed' => Inhabitant::STATUS_MIGRATED_OUT,
                default => Inhabitant::STATUS_ACTIVE,
            };
            $this->resident($barangay, $excluded, 'Excluded'.$number, Inhabitant::RESIDENCE_HERE, $status);
        }
        Household::create(['barangay_id' => $barangay->id, 'household_number' => 'empty']);
        $otherHousehold = Household::create(['barangay_id' => $other->id, 'household_number' => '001']);
        $this->resident($other, $otherHousehold, 'OtherBarangay', Inhabitant::RESIDENCE_HERE);
        $this->actingAs($staff);

        foreach ([1, 2] as $page) {
            $this->get(route('barangay.registry.active', ['page' => $page]))->assertOk()
                ->assertViewHas('reportHouseholdCount', 2)
                ->assertSee('id="registry-records"', false)
                ->assertSee('#registry-records', false)
                ->assertSee('<dt>Households in this report</dt><dd>2</dd>', false);
        }
        $this->get(route('barangay.registry.active', ['search' => 'SecondHousehold']))->assertOk()
            ->assertViewHas('reportHouseholdCount', 1)->assertSee('<dt>Households in results</dt><dd>1</dd>', false)
            ->assertSee('Clear search');
        $this->get(route('barangay.registry.active', ['search' => 'NoMatchingResident']))->assertOk()
            ->assertViewHas('reportHouseholdCount', 0)
            ->assertSee('No residents match your search.');

        foreach (['consolidated' => 2, 'registered' => 1, 'living_elsewhere' => 1, 'unconfirmed' => 0] as $scope => $expected) {
            $this->get(route('barangay.registry.print', ['scope' => $scope]))->assertOk()
                ->assertViewHas('reportHouseholdCount', $expected)
                ->assertSee('HOUSEHOLDS IN THIS REPORT: '.$expected);
            $sheet = simplexml_load_string($this->worksheet($this->get(route('barangay.registry.download', ['scope' => $scope]))->assertOk()->getContent()));
            $sheet->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertSame('HOUSEHOLDS IN THIS REPORT: '.$expected, (string) $sheet->xpath('s:sheetData/s:row/s:c[@r="A2"]/s:is/s:t')[0]);
            $this->assertNotEmpty($sheet->xpath('s:mergeCells/s:mergeCell[@ref="A2:R2"]'));
        }
    }

    private function resident(Barangay $barangay, Household $household, string $firstName, string $residence, string $status = Inhabitant::STATUS_ACTIVE): void
    {
        Inhabitant::create([
            'barangay_id' => $barangay->id, 'household_id' => $household->id,
            'first_name' => $firstName, 'last_name' => 'Example', 'sex' => 'Female',
            'status' => $status, 'residence_status' => $residence,
        ]);
    }

    private function worksheet(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'registry-test-');
        $this->assertNotFalse($path);
        try {
            file_put_contents($path, $contents);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path) === true);
            try {
                $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
                $this->assertIsString($sheet);

                return $sheet;
            } finally {
                $zip->close();
            }
        } finally {
            unlink($path);
        }
    }
}
