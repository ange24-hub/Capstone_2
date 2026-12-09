<?php

namespace Tests\Feature;

use App\Models\{Barangay, DocumentRequest, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BarangayDocumentRequestPaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_are_scoped_ordered_and_keep_full_pending_totals(): void
    {
        $barangay = Barangay::firstOrFail();
        $otherBarangay = Barangay::whereKeyNot($barangay->id)->firstOrFail();
        $secretary = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => $barangay->id]);
        $resident = User::factory()->create(['barangay_id' => $barangay->id]);
        $createdAt = now()->subDay();

        foreach (range(1, 9) as $index) {
            DocumentRequest::create([
                'resident_id' => $resident->id,
                'barangay_id' => $index >= 8 ? $otherBarangay->id : $barangay->id,
                'reference_number' => 'BRGY-PAGE-'.$index,
                'document_type' => DocumentRequest::TYPE_INDIGENCY,
                'purpose' => 'Employment assistance',
                'status' => in_array($index, [7, 9], true) ? DocumentRequest::STATUS_COMPLETED : DocumentRequest::STATUS_PENDING,
                'payment_status' => DocumentRequest::PAYMENT_NOT_REQUIRED,
            ])->forceFill(['created_at' => $createdAt])->save();
        }

        $this->actingAs($secretary)->get(route('barangay.document-requests.index'))
            ->assertOk()->assertSee('BRGY-PAGE-6')->assertSee('BRGY-PAGE-2')
            ->assertDontSee('BRGY-PAGE-1')->assertDontSee('BRGY-PAGE-7')->assertDontSee('BRGY-PAGE-8')
            ->assertSee(route('barangay.document-requests.history'))
            ->assertSee('document_page=2#document-requests', false)
            ->assertSee('aria-current="page"', false)
            ->assertViewHas('pendingDocuments', 6)
            ->assertViewHas('barangayDocumentRequests', fn ($requests) => $requests->total() === 6 && $requests->count() === 5);

        $this->get(route('barangay.document-requests.index', ['document_page' => 2]))
            ->assertOk()->assertDontSee('BRGY-PAGE-2')->assertSee('BRGY-PAGE-1')
            ->assertDontSee('BRGY-PAGE-3')->assertDontSee('BRGY-PAGE-8')
            ->assertViewHas('pendingDocuments', 6)
            ->assertViewHas('barangayDocumentRequests', fn ($requests) => $requests->total() === 6 && $requests->count() === 1);

        $this->get(route('dashboard.barangay'))
            ->assertOk()->assertViewHas('pendingDocuments', 6);

        $this->get(route('barangay.document-requests.index', ['document_page' => 99]))
            ->assertOk()->assertSee('No requests on this page')->assertSee('Return to the first page');

        $completed = DocumentRequest::where('reference_number', 'BRGY-PAGE-6')->firstOrFail();
        $this->put(route('barangay.document-requests.update', $completed), [
            'status' => DocumentRequest::STATUS_COMPLETED,
            'remarks' => 'Collected by resident',
        ])->assertRedirect(route('barangay.document-requests.history'));
        $this->get(route('barangay.document-requests.history'))
            ->assertOk()->assertSeeInOrder(['BRGY-PAGE-6', 'BRGY-PAGE-7'])
            ->assertSee('Collected by resident')->assertDontSee('BRGY-PAGE-5')
            ->assertDontSee('BRGY-PAGE-9')->assertDontSee('Save Update');
        $this->get(route('barangay.document-requests.index'))
            ->assertOk()->assertDontSee('BRGY-PAGE-6')->assertDontSee('BRGY-PAGE-7');
    }

    public function test_empty_queue_has_no_pagination_controls(): void
    {
        $secretary = User::factory()->create(['role' => User::ROLE_BARANGAY, 'barangay_id' => Barangay::firstOrFail()->id]);

        $this->actingAs($secretary)->get(route('barangay.document-requests.index'))
            ->assertOk()->assertSee('No requests to process')
            ->assertDontSee('aria-label="Document request pages"', false)
            ->assertViewHas('pendingDocuments', 0);
    }
}
