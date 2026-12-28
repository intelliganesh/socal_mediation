<?php

namespace Tests\Feature;

use App\Models\Consultation;
use App\Models\ConsultationType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * QA bug SMC-007: the booking site lets a visitor reach step 3 without entering any details.
 * Whatever the site does, the API must never create a booking without contact details.
 */
class BookingCompletionValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-07-01'));
        $this->seed();
        Mail::fake();
    }

    public function test_booking_without_contact_details_is_refused_and_nothing_is_created(): void
    {
        $type = ConsultationType::where('slug', 'legal-professional-consultation')->firstOrFail();
        $draftId = $this->postJson('/api/v1/consultations/draft', ['consultation_type_id' => $type->id])
            ->assertCreated()
            ->json('data.uuid');

        $cases = [
            'nothing entered' => [[], 'Consultation mode is required before completing the consultation.'],
            'no name' => [['consultation_mode' => 'phone', 'primary_client' => ['email' => 'client@example.com']], 'Primary client first name is required before completing the consultation.'],
            'no email' => [['consultation_mode' => 'phone', 'primary_client' => ['first_name' => 'Client']], 'Primary client email is required before completing the consultation.'],
        ];

        foreach ($cases as $case => [$details, $message]) {
            $this->postJson("/api/v1/consultations/{$draftId}/complete", $details + [
                'starts_at' => '2026-09-08T10:00:00',
                'payment_mode' => 'full',
                'payment_method' => 'card',
            ])->assertUnprocessable()->assertJsonPath('message', $message);

            $draft = Consultation::findOrFail($draftId);
            $this->assertSame('draft', $draft->status, $case);
            $this->assertNull($draft->starts_at, $case);
            $this->assertSame(0, $draft->paymentRequests()->count(), $case);
        }

        Mail::assertNothingSent();
    }

    public function test_completing_without_a_draft_is_not_found(): void
    {
        $this->postJson('/api/v1/consultations/00000000-0000-4000-8000-000000000000/complete', [
            'starts_at' => '2026-09-08T10:00:00',
        ])->assertNotFound();
    }
}
