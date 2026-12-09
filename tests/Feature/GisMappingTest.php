<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Household;
use App\Models\Inhabitant;
use App\Models\User;
use App\Services\GisLayers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GisMappingTest extends TestCase
{
    use RefreshDatabase;

    public function test_map_member_list_includes_every_qualifying_name_once_and_enforces_barangay_scope(): void
    {
        $area = Barangay::where('name', 'San Isidro')->firstOrFail();
        $home = Household::create(['barangay_id' => $area->id, 'household_number' => 'Member list']);
        foreach (['One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven'] as $first) {
            $home->inhabitants()->create(['barangay_id' => $area->id, 'first_name' => $first, 'last_name' => 'Example', 'sex' => 'Female']);
        }
        $home->inhabitants()->create(['barangay_id' => $area->id, 'first_name' => 'Ana', 'last_name' => 'Example', 'sex' => 'Female',
            'birth_date' => today()->subYears(65), 'remarks' => 'PWD']);
        $url = route('spatial.households.members', $home);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]))->getJson($url)
            ->assertOk()->assertExactJson([['name' => 'Ana Example', 'senior' => true, 'pwd' => true]]);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => Barangay::where('name', 'Looc')->value('id')]))
            ->getJson($url)->assertForbidden()->assertDontSee('Ana Example');
    }

    public function test_household_marker_categories_use_recorded_members_and_match_the_legend(): void
    {
        $area = Barangay::where('name', 'San Isidro')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]);
        $birthday = today()->subYearsNoOverflow(60)->toDateString();
        $cases = [
            'household' => [[null, 'Possible PWD'], [null, 'SC', Inhabitant::STATUS_INACTIVE]],
            'senior' => [[$birthday, null]],
            'pwd' => [[null, 'PWD']],
            'senior_pwd' => [[null, 'SC'], [null, 'Person with disability']],
        ];
        foreach ($cases as $category => $members) {
            $home = Household::create(['barangay_id' => $area->id, 'household_number' => $category, 'latitude' => 10.26, 'longitude' => 125.02]);
            foreach ($members as $member) {
                $home->inhabitants()->create(['barangay_id' => $area->id, 'first_name' => 'Map', 'last_name' => 'Resident', 'sex' => 'Female',
                    'birth_date' => $member[0], 'remarks' => $member[1], 'status' => $member[2] ?? Inhabitant::STATUS_ACTIVE]);
            }
        }
        $response = $this->actingAs($staff)->get(route('spatial.index'))->assertOk()->assertSee('Household with both senior and PWD records');
        $pins = $response->viewData('markers')->pluck('pin_category', 'household_number');
        foreach (array_keys($cases) as $category) {
            $this->assertSame($category, $pins[$category]);
        }
    }

    public function test_staff_can_save_a_named_household_and_see_its_marker_without_creating_residents(): void
    {
        $area = Barangay::where('name', 'San Isidro')->firstOrFail();
        $user = User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]);
        $point = $this->location($area);
        $this->actingAs($user)->post(route('spatial.households.store'), [
            'barangay_id' => $area->id, 'household_name' => 'Santos Family',
            'latitude' => $point[1], 'longitude' => $point[0],
        ])->assertRedirect(route('spatial.index', ['barangay_id' => $area->id]))
            ->assertSessionHas('mapped_household_id');
        $household = Household::where('household_name', 'Santos Family')->firstOrFail();
        $this->assertStringStartsWith('GIS-', $household->household_number);
        $this->assertEqualsWithDelta($point[1], (float) $household->latitude, 0.0000001);
        $this->assertEqualsWithDelta($point[0], (float) $household->longitude, 0.0000001);
        $this->assertDatabaseCount('inhabitants', 0);
        $this->get(route('spatial.index', ['barangay_id' => $area->id]))->assertOk()
            ->assertSee('Santos Family')->assertSee('Add household')
            ->assertViewHas('householdCount', 1)->assertViewHas('populationCount', 0)
            ->assertViewHas('markers', fn ($markers) => $markers->first()['household_name'] === 'Santos Family');
    }

    public function test_household_save_enforces_scope_valid_coordinates_and_unique_number(): void
    {
        $area = Barangay::where('name', 'San Isidro')->firstOrFail();
        $other = Barangay::where('name', 'Canlupao')->firstOrFail();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]));
        $point = $this->location($area);
        $payload = ['barangay_id' => $area->id, 'household_name' => 'Test Family', 'household_number' => 'HH-MAP-1',
            'latitude' => $point[1], 'longitude' => $point[0]];
        $this->postJson(route('spatial.households.store'), array_replace($payload, ['barangay_id' => $other->id]))->assertForbidden();
        $this->post(route('spatial.households.store'), $payload)->assertRedirect();
        $this->assertDatabaseHas('households', ['household_number' => 'HH-MAP-1', 'barangay_id' => $area->id]);
        $this->assertDatabaseMissing('households', ['barangay_id' => $other->id]);
        $this->postJson(route('spatial.households.store'), $payload)->assertUnprocessable()->assertJsonValidationErrors('household_number');
        $this->postJson(route('spatial.households.store'), array_replace($payload, [
            'household_number' => 'HH-MAP-2', 'household_name' => ' ', 'latitude' => 91, 'longitude' => -181,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['household_name', 'latitude', 'longitude']);
        $this->postJson(route('spatial.households.store'), ['household_name' => 'Missing location'])
            ->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude']);
        $this->assertDatabaseCount('households', 1);
    }

    public function test_household_creation_requires_approved_staff_and_assignment(): void
    {
        $this->post(route('spatial.households.store'), [])->assertRedirect(route('login'));
        foreach ([['role' => User::ROLE_RESIDENT], ['role' => User::ROLE_BARANGAY, 'barangay_id' => null]] as $attributes) {
            $this->actingAs(User::factory()->create($attributes))->post(route('spatial.households.store'), [])->assertForbidden();
        }
        $user = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => Barangay::firstOrFail()->id,
            'approval_status' => User::APPROVAL_PENDING]);
        $this->actingAs($user)->post(route('spatial.households.store'), [])->assertRedirect(route('approval.pending'));
        $this->assertDatabaseCount('households', 0);
    }

    public function test_municipal_map_loads_the_imported_layers_without_merging_buildings_into_registry_totals(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]);
        $this->actingAs($user)->get(route('spatial.index'))->assertOk()
            ->assertSee('GIS Mapping')->assertSee('vendor/leaflet/leaflet.js')
            ->assertSee('gis-map-config')->assertViewHas('householdCount', 0)
            ->assertViewHas('barangayCount', 29)->assertViewHas('sourceBuildingCount', 4001)
            ->assertViewHas('sourceBoundaryReviewCount', 104)
            ->assertDontSee('source building points fall outside their assigned barangay boundary');
        $this->getJson(route('spatial.layers', 'barangay-boundaries'))->assertOk()->assertJsonCount(29, 'features');
        $points = $this->getJson(route('spatial.layers', 'building-points'))
            ->assertOk()->assertJsonCount(4001, 'features')->assertHeader('Content-Type', 'application/geo+json');
        $this->assertStringContainsString('no-store', $points->headers->get('Cache-Control'));
        $this->assertSame(['barangay', 'barangay_code', 'within_barangay_boundary'], array_keys($points->json('features.0.properties')));
        $this->assertCount(104, array_filter($points->json('features'), fn ($feature) => ! $feature['properties']['within_barangay_boundary']));
        foreach (['municipal-boundary', 'flood', 'landslide', 'storm-surge'] as $layer) {
            $response = $this->get(route('spatial.layers', $layer))->assertOk()
                ->assertHeader('Content-Type', 'application/geo+json');
            $this->assertSame(resource_path('gis/'.GisLayers::FILES[$layer]), $response->baseResponse->getFile()->getPathname());
        }
        $this->getJson(route('spatial.layers', 'unknown'))->assertNotFound();
    }

    public function test_possible_rbi_matches_require_exact_numbers_inside_the_selected_barangay(): void
    {
        $area = Barangay::where('name', 'Anahawan')->firstOrFail();
        foreach (['60', '034', '3'] as $number) {
            Household::create(['barangay_id' => $area->id, 'household_number' => $number]);
        }
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]));
        $this->getJson(route('spatial.layers', ['layer' => 'possible-rbi-matches', 'barangay_id' => $area->id]))
            ->assertOk()->assertJsonCount(1, 'features')
            ->assertJsonPath('features.0.properties.household_number', '60')
            ->assertJsonPath('features.0.properties.barangay', 'Anahawan');
        $this->assertSame(0, Household::whereNotNull('latitude')->count());
    }

    public function test_confirming_a_named_pin_saves_only_that_households_source_coordinates(): void
    {
        $area = Barangay::where('name', 'Anahawan')->firstOrFail();
        $home = Household::create(['barangay_id' => $area->id, 'household_number' => '60', 'address' => 'Test address']);
        $home->inhabitants()->create(['barangay_id' => $area->id, 'first_name' => 'Test', 'last_name' => 'Head',
            'relationship_to_head' => 'Head', 'sex' => 'Female', 'remarks' => 'PWD']);
        $layer = route('spatial.layers', ['layer' => 'possible-rbi-matches', 'barangay_id' => $area->id]);
        $url = route('spatial.households.confirm', $home);
        $otherArea = Barangay::where('name', 'Canlupao')->firstOrFail();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $otherArea->id]));
        $point = $this->getJson($layer)->assertOk()->assertJsonPath('features.0.properties.household_name', 'Household head: Test Head')
            ->assertJsonPath('features.0.properties.pin_category', 'household')
            ->json('features.0.geometry.coordinates');
        $payload = ['hsn' => 60, 'latitude' => round($point[1], 7), 'longitude' => round($point[0], 7)];
        $this->postJson($url, $payload)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]));
        $this->getJson($layer)->assertOk()->assertJsonPath('features.0.properties.pin_category', 'pwd');
        $this->postJson($url, array_replace($payload, ['latitude' => 0]))->assertUnprocessable();
        $this->assertNull($home->fresh()->latitude);
        $this->post($url, $payload)->assertSessionHas('mapped_household_id', $home->id);
        $this->post($url, $payload)->assertSessionHas('mapped_household_id', $home->id);
        $home->refresh();
        $this->assertSame($payload['latitude'], (float) $home->latitude);
        $this->assertSame($payload['longitude'], (float) $home->longitude);
        $this->assertSame('Test address', $home->address);
        $this->assertNull($home->household_name);
        $this->getJson($layer)->assertOk()->assertJsonCount(0, 'features');
        $this->get(route('spatial.index'))->assertOk()->assertViewHas('markers', fn ($pins) => $pins->first()['household_name'] === 'Household head: Test Head');
        $home->update(['latitude' => $payload['latitude'] + .01]);
        $this->postJson($url, $payload)->assertUnprocessable();
    }

    public function test_resident_search_distinguishes_households_with_and_without_a_pin_and_limits_secretary_scope(): void
    {
        $area = Barangay::where('name', 'San Isidro')->firstOrFail();
        $other = Barangay::where('name', 'Canlupao')->firstOrFail();
        $staff = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]);
        foreach ([[$area, 'Mapped', 10.26], [$area, 'Unmapped', null], [$other, 'Foreign', 10.27]] as [$barangay, $middle, $latitude]) {
            $home = Household::create(['barangay_id' => $barangay->id, 'household_number' => $middle, 'latitude' => $latitude, 'longitude' => 125.02]);
            $home->inhabitants()->create(['barangay_id' => $barangay->id, 'first_name' => 'Jane', 'middle_name' => $middle, 'last_name' => 'Cruz', 'sex' => 'Female']);
        }
        $this->actingAs($staff)->get(route('spatial.index', ['resident' => 'Cruz, Jane']))->assertOk()
            ->assertSee('Jane Mapped Cruz')->assertSee('data-zoom-household=', false)->assertSee('No saved location')
            ->assertViewHas('searchResults', fn ($results) => $results->pluck('household_number')->all() === ['Mapped', 'Unmapped'])
            ->assertViewHas('searchHouseholdId', Household::where('household_number', 'Mapped')->sole()->id);
    }

    public function test_household_search_prefers_an_exact_name_or_number_and_skips_unmapped_pins(): void
    {
        $area = Barangay::where('name', 'San Isidro')->firstOrFail();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]));
        $home = Household::create(['barangay_id' => $area->id, 'household_number' => '42', 'household_name' => 'Example Family',
            'latitude' => 10.26, 'longitude' => 125.02]);
        $unmapped = Household::create(['barangay_id' => $area->id, 'household_number' => '4', 'household_name' => 'Example']);
        foreach (['42', 'example family'] as $query) {
            $this->get(route('spatial.index', ['resident' => $query]))->assertOk()
                ->assertViewHas('searchHouseholdId', $home->id)->assertSee('Example Family');
        }
        foreach (['4', 'unmatched name'] as $query) {
            $response = $this->get(route('spatial.index', ['resident' => $query]))->assertOk();
            $this->assertNull($response->viewData('searchHouseholdId'));
            $response->assertViewHas('searchReviewIds', $query === '4' ? [$unmapped->id] : []);
        }
    }

    public function test_secretary_sees_whole_municipality_but_only_own_households_are_editable(): void
    {
        $area = Barangay::where('name', 'San Isidro')->firstOrFail();
        $other = Barangay::where('name', 'Canlupao')->firstOrFail();
        $user = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]);
        foreach ([$area, $other] as $barangay) {
            $household = Household::create(['barangay_id' => $barangay->id, 'household_number' => 'GIS-'.$barangay->id,
                'latitude' => 10.26, 'longitude' => 125.02]);
            Inhabitant::create(['barangay_id' => $barangay->id, 'household_id' => $household->id,
                'first_name' => 'Map', 'last_name' => 'Resident', 'sex' => 'Female']);
        }
        $this->actingAs($user)->get(route('spatial.index', ['barangay_id' => $other->id]))->assertOk()
            ->assertViewHas('selectedBarangayId', null)->assertViewHas('householdCount', 2)
            ->assertViewHas('populationCount', 2)
            ->assertViewHas('markers', fn ($markers) => $markers->where('barangay', 'San Isidro')->first()['edit_url'] !== null
                && $markers->where('barangay', 'Canlupao')->first()['edit_url'] === null);
        $response = $this->getJson(route('spatial.layers', ['layer' => 'building-points', 'barangay_id' => $other->id]))->assertOk();
        $response->assertJsonCount(4001, 'features');
        $this->getJson(route('spatial.layers', 'barangay-boundaries'))->assertOk()->assertJsonCount(29, 'features');
    }

    public function test_gis_names_match_registry_aliases_and_municipal_filters(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]));
        foreach (['Banday', 'Bogo', 'Punong', 'Higosoan', 'San Antonio', 'San Agustin'] as $name) {
            $area = Barangay::where('name', $name)->firstOrFail();
            $boundaries = $this->getJson(route('spatial.layers', ['layer' => 'barangay-boundaries', 'barangay_id' => $area->id]))
                ->assertOk()->assertJsonCount(1, 'features');
            $code = (string) $boundaries->json('features.0.properties.BARANGAY_C');
            $points = $this->getJson(route('spatial.layers', ['layer' => 'building-points', 'barangay_id' => $area->id]))->assertOk();
            $this->assertNotEmpty($points->json('features'));
            $this->assertSame([$code], array_values(array_unique(array_column(array_column($points->json('features'), 'properties'), 'barangay_code'))));
        }
        $this->getJson(route('spatial.index', ['barangay_id' => 'invalid']))->assertUnprocessable();
        $this->getJson(route('spatial.layers', ['layer' => 'building-points', 'barangay_id' => 999999]))->assertUnprocessable();
    }

    public function test_map_layer_urls_stay_on_the_current_origin_behind_a_deployment_proxy(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]));
        $area = Barangay::where('name', 'San Isidro')->firstOrFail();
        $response = $this->get(route('spatial.index', ['barangay_id' => $area->id]))->assertOk();
        foreach ($response->viewData('layerUrls') as $key => $url) {
            $this->assertSame(route('spatial.layers', ['layer' => $key, 'barangay_id' => $area->id], false), $url);
            $this->assertStringStartsWith('/spatial-visualization/layers/', $url);
        }
    }

    public function test_municipal_staff_cannot_save_a_location_outside_the_selected_barangay(): void
    {
        $area = Barangay::where('name', 'San Isidro')->firstOrFail();
        $other = Barangay::where('name', 'Canlupao')->firstOrFail();
        $point = $this->location($other);
        $ownPoint = $this->location($area);
        $household = Household::create(['barangay_id' => $area->id, 'household_number' => 'MAP-KEEP',
            'household_name' => 'Original', 'latitude' => $ownPoint[1], 'longitude' => $ownPoint[0]]);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]));
        $payload = ['barangay_id' => $area->id, 'household_name' => 'Outside', 'latitude' => $point[1], 'longitude' => $point[0]];
        $this->postJson(route('spatial.households.store'), $payload)->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->putJson(route('spatial.households.update', $household), $payload)->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->assertDatabaseCount('households', 1);
        $this->assertSame('Original', $household->fresh()->household_name);
        $this->assertEqualsWithDelta($ownPoint[1], (float) $household->fresh()->latitude, 0.0000001);
    }

    public function test_map_reports_households_missing_coordinates_in_the_selected_scope(): void
    {
        $area = Barangay::where('name', 'San Isidro')->firstOrFail();
        $other = Barangay::where('name', 'Canlupao')->firstOrFail();
        Household::create(['barangay_id' => $area->id, 'household_number' => 'MISSING']);
        Household::create(['barangay_id' => $area->id, 'household_number' => 'PARTIAL', 'latitude' => 10.26]);
        Household::create(['barangay_id' => $other->id, 'household_number' => 'OTHER-MISSING']);
        $point = $this->location($area);
        Household::create(['barangay_id' => $area->id, 'household_number' => 'MAPPED', 'latitude' => $point[1], 'longitude' => $point[0]]);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MUNICIPAL_LGU]));
        $this->get(route('spatial.index', ['barangay_id' => $area->id]))->assertOk()
            ->assertViewHas('unmappedHouseholdCount', 2)->assertViewHas('householdCount', 1)
            ->assertViewHas('barangayCount', 1)->assertViewHas('sourceBuildingCount', 320)
            ->assertDontSee('registered households still need valid coordinates')
            ->assertSee('Map an existing household')
            ->assertViewHas('unmappedHouseholds', fn ($households) => $households->count() === 2
                && $households->every(fn ($household) => $household->barangay_id === $area->id));
        $this->get(route('spatial.index'))->assertOk()->assertViewHas('unmappedHouseholdCount', 3);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]));
        $this->get(route('spatial.index'))->assertOk()->assertViewHas('unmappedHouseholdCount', 3)
            ->assertViewHas('unmappedHouseholds', fn ($households) => $households->count() === 2
                && $households->every(fn ($household) => $household->barangay_id === $area->id));
    }

    public function test_barangay_boundary_vertices_are_accepted_as_locations(): void
    {
        $area = Barangay::where('name', 'San Isidro')->firstOrFail();
        $layers = app(GisLayers::class);
        $geometry = $layers->read('barangay-boundaries', $area)['features'][0]['geometry'];
        $point = $geometry['type'] === 'Polygon' ? $geometry['coordinates'][0][0] : $geometry['coordinates'][0][0][0];
        $this->assertTrue($layers->contains($area, $point[1], $point[0]));
    }

    private function location(Barangay $area): array
    {
        $layers = app(GisLayers::class);
        foreach ($layers->read('building-points', $area)['features'] as $feature) {
            $point = $feature['geometry']['coordinates'];
            if ($layers->contains($area, $point[1], $point[0])) {
                return $point;
            }
        }
        $this->fail('No interior source point for '.$area->name);
    }

    public function test_secretary_can_edit_own_household_but_cannot_edit_or_move_into_another_barangay(): void
    {
        $area = Barangay::where('name', 'San Isidro')->firstOrFail();
        $other = Barangay::where('name', 'Canlupao')->firstOrFail();
        $ownPoint = $this->location($area);
        $otherPoint = $this->location($other);
        $own = Household::create(['barangay_id' => $area->id, 'household_number' => 'MAP-OWN', 'household_name' => 'Original',
            'latitude' => $ownPoint[1], 'longitude' => $ownPoint[0]]);
        $foreign = Household::create(['barangay_id' => $other->id, 'household_number' => 'MAP-OTHER']);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $area->id]));
        $payload = ['barangay_id' => $area->id, 'household_number' => 'MAP-OWN', 'household_name' => 'Updated Family',
            'latitude' => $ownPoint[1], 'longitude' => $ownPoint[0]];
        $this->get(route('spatial.index', ['edit_household' => $own->id]))->assertOk()->assertSee('Edit household')->assertSee('Original');
        $this->put(route('spatial.households.update', $own), $payload)->assertRedirect();
        $this->assertSame('Updated Family', $own->fresh()->household_name);
        $this->get(route('spatial.index', ['edit_household' => $foreign->id]))->assertForbidden();
        $this->putJson(route('spatial.households.update', $foreign), $payload)->assertForbidden();
        $this->putJson(route('spatial.households.update', $own), array_replace($payload, ['barangay_id' => $other->id]))->assertForbidden();
        $outside = array_replace($payload, ['latitude' => $otherPoint[1], 'longitude' => $otherPoint[0]]);
        $this->putJson(route('spatial.households.update', $own), $outside)->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->postJson(route('spatial.households.store'), array_replace($outside, ['household_number' => 'NEW-OUTSIDE']))->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->assertDatabaseCount('households', 2);
        $this->assertEqualsWithDelta($ownPoint[1], (float) $own->fresh()->latitude, 0.0000001);
    }

    public function test_map_and_layers_require_staff_access_and_an_assigned_secretary(): void
    {
        $urls = [route('spatial.index'), route('spatial.layers', 'building-points')];
        foreach ($urls as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
        foreach ([['role' => User::ROLE_RESIDENT], ['role' => User::ROLE_BARANGAY, 'barangay_id' => null]] as $attributes) {
            $this->actingAs(User::factory()->create($attributes));
            foreach ($urls as $url) {
                $this->get($url)->assertForbidden();
            }
        }
    }
}
