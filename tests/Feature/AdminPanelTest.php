<?php

namespace Tests\Feature;

use App\Jobs\ProcessConsultationCancellation;
use App\Mail\AdminConsultationRescheduledMail;
use App\Mail\ConsultationCancellationMail;
use App\Mail\ConsultationConclusionMail;
use App\Mail\ConsultationConfirmationMail;
use App\Mail\ConsultationPaymentLinkMail;
use App\Mail\ConsultationPaymentReminderMail;
use App\Mail\ConsultationQuestionnaireMail;
use App\Mail\ConsultationZoomLinkMail;
use App\Models\AppSetting;
use App\Models\Consultation;
use App\Models\ExternalCalendarEvent;
use App\Models\PaymentRequest;
use App\Models\QuestionnaireSubmission;
use App\Models\User;
use App\Services\Integrations\OutlookCalendarClient;
use App\Services\QuestionnaireTemplateService;
use App\Services\QuestionnaireWorkflowService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_favicon_matches_user_application_access(): void
    {
        $this->seed();

        $globalAdmin = User::where('email', 'admin@socal.test')->firstOrFail();
        $socalAdmin = User::create([
            'name' => 'SoCal Admin',
            'email' => 'socal.favicon@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'application' => 'socal',
        ]);
        $legalAdmin = User::create([
            'name' => 'Legal Admin',
            'email' => 'legal.favicon@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'application' => 'legal',
        ]);

        foreach ([
            [$globalAdmin, 'smc_sl.ico'],
            [$socalAdmin, 'smc.ico'],
            [$legalAdmin, 'sl.ico'],
        ] as [$user, $icon]) {
            $this->actingAs($user)
                ->get(route('admin.dashboard'))
                ->assertOk()
                ->assertSee('href="'.asset('admin-icons/'.$icon).'"', false);
        }
    }

    public function test_admin_panel_no_longer_links_to_api_documentation(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            // The API Documentation menu link was removed on purpose.
            ->assertDontSee('API Documentation')
            ->assertDontSee('/api/documentation');
    }

    public function test_global_admin_can_manage_application_scoped_users(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('Users')
            ->assertSee('All Applications');

        $this->actingAs($admin)
            ->post(route('admin.users.store'), [
                'name' => 'Legal Admin',
                'email' => 'legal.admin@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'admin',
                'application' => 'legal',
            ])
            ->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseHas('users', [
            'email' => 'legal.admin@example.com',
            'role' => 'admin',
            'application' => 'legal',
        ]);
    }

    public function test_scoped_admin_can_manage_users_only_for_their_application(): void
    {
        $this->seed();

        $user = User::create([
            'name' => 'SoCal Admin',
            'email' => 'socal.admin@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'application' => 'socal',
        ]);

        $this->actingAs($user)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('Users');

        $this->actingAs($user)
            ->post(route('admin.users.store'), [
                'name' => 'Scoped User',
                'email' => 'scoped.user@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'user',
                'application' => 'legal',
            ])
            ->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseHas('users', [
            'email' => 'scoped.user@example.com',
            'role' => 'user',
            'application' => 'socal',
        ]);
    }

    public function test_global_admin_can_manage_new_consultation_notification_settings(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.settings.edit'))
            ->assertOk()
            ->assertSee('Send admin consultation notifications')
            ->assertSee('Notification Recipients');

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), [
                'new_consultation_notifications_enabled' => '1',
                'new_consultation_notification_emails' => "owner@example.com\nmanager@example.com, owner@example.com",
            ])
            ->assertRedirect(route('admin.settings.edit'));

        $this->assertDatabaseHas('app_settings', [
            'key' => 'admin_new_consultation_notifications',
        ]);

        $this->assertSame([
            'enabled' => true,
            'emails' => ['owner@example.com', 'manager@example.com'],
        ], AppSetting::where('key', 'admin_new_consultation_notifications')->firstOrFail()->value);
    }

    public function test_scoped_admin_can_access_settings(): void
    {
        $this->seed();

        $user = User::create([
            'name' => 'SoCal Admin',
            'email' => 'socal.settings@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'application' => 'socal',
        ]);

        $this->actingAs($user)
            ->get(route('admin.settings.edit'))
            ->assertOk();
    }

    public function test_user_role_has_full_booking_operations_but_no_admin_only_sections(): void
    {
        $this->seed();

        $user = User::create([
            'name' => 'Legal User',
            'email' => 'legal.user@example.com',
            'password' => 'password123',
            'role' => 'user',
            'application' => 'legal',
        ]);
        $consultation = Consultation::where('booking_number', 'SAMPLE-08')->firstOrFail();

        $this->actingAs($user)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Consultations')
            ->assertSee('Calendar')
            ->assertDontSee('Website Forms')
            ->assertDontSee(route('admin.users.index'))
            ->assertDontSee(route('admin.settings.edit'));
        $this->actingAs($user)->get(route('admin.consultations.index'))->assertOk();
        $this->actingAs($user)->get(route('admin.consultations.show', $consultation))->assertOk();
        $this->actingAs($user)->get(route('admin.calendar.index'))->assertOk();

        $this->actingAs($user)
            ->post(route('admin.consultations.statuses', $consultation), [
                'status' => $consultation->status,
                'payment_status' => $consultation->payment_status,
            ])
            ->assertRedirect();

        $this->actingAs($user)->get(route('admin.website-forms.index'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.users.index'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.settings.edit'))->assertForbidden();
    }

    public function test_user_role_can_be_given_all_application_access(): void
    {
        $this->seed();

        $user = User::create([
            'name' => 'All Applications User',
            'email' => 'all.apps.user@example.com',
            'password' => 'password123',
            'role' => 'user',
            'application' => null,
        ]);

        $this->actingAs($user)
            ->get(route('admin.consultations.index'))
            ->assertOk()
            ->assertSee('SoCal Mediation Center')
            ->assertSee('Law Office');

        $this->actingAs($user)
            ->get(route('admin.calendar.index'))
            ->assertOk()
            ->assertSee('All Applications');
    }

    public function test_scoped_admin_only_sees_assigned_application_data(): void
    {
        $this->seed();

        $user = User::create([
            'name' => 'SoCal Admin',
            'email' => 'socal.scope@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'application' => 'socal',
        ]);
        $month = Consultation::where('booking_number', 'SAMPLE-02')->firstOrFail()->starts_at->format('Y-m');

        $this->actingAs($user)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('SoCal Mediation Center')
            ->assertDontSee('Legal Consultation');

        $this->actingAs($user)
            ->get(route('admin.consultations.index', ['application' => 'legal']))
            ->assertOk()
            ->assertSee('SAMPLE-02')
            ->assertDontSee('SAMPLE-07');

        $this->actingAs($user)
            ->get(route('admin.calendar.index', ['application' => 'legal', 'month' => $month]))
            ->assertOk()
            ->assertSee('1/2 Day Mediation')
            ->assertDontSee('Professional Consultation');
    }

    public function test_dashboard_payment_mix_uses_scoped_payment_status_counts(): void
    {
        $this->seed();

        $user = User::create([
            'name' => 'Legal Admin',
            'email' => 'legal.mix@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'application' => 'legal',
        ]);

        Consultation::where('application', 'legal')->update(['payment_status' => 'pending']);
        Consultation::where('booking_number', 'SAMPLE-08')->update(['payment_status' => 'partially_paid']);

        $this->actingAs($user)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Payment Mix')
            ->assertSee('0% (0)')
            ->assertSee('67% (2)')
            ->assertSee('33% (1)')
            ->assertDontSee('55% (0)');
    }

    public function test_scoped_admin_cannot_open_or_update_other_application_consultation(): void
    {
        $this->seed();

        $user = User::create([
            'name' => 'SoCal Admin',
            'email' => 'socal.direct@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'application' => 'socal',
        ]);
        $legalConsultation = Consultation::where('booking_number', 'SAMPLE-07')->firstOrFail();

        $this->actingAs($user)
            ->get(route('admin.consultations.show', $legalConsultation))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.consultations.statuses', $legalConsultation), [
                'status' => 'scheduled',
                'payment_status' => 'paid',
            ])
            ->assertForbidden();
    }

    public function test_consultation_detail_actions_follow_payment_state(): void
    {
        $this->seed();
        Mail::fake();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $paidConsultation = Consultation::where('booking_number', 'SAMPLE-04')->firstOrFail();
        $partialConsultation = Consultation::where('booking_number', 'SAMPLE-03')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $paidConsultation))
            ->assertOk()
            ->assertSee('Admin Actions')
            ->assertSee('Questionnaire Reminder')
            ->assertDontSee('Payment Reminder')
            ->assertDontSee('Send Payment Links');

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $partialConsultation))
            ->assertOk()
            ->assertSee('Participants')
            ->assertSee('Payment Progress')
            ->assertSee('Email Activity')
            ->assertSee('Sarah Thompson')
            ->assertSee('Meeting Mode')
            ->assertSee('Zoom')
            ->assertSee('Outlook Calendar')
            ->assertSee('Copy Payment Link')
            ->assertSee('Send Reminder')
            ->assertSee('Payment Reminder')
            ->assertDontSee('Questionnaire Reminder')
            ->assertSee('Sync This Booking To Outlook');

        $this->actingAs($admin)
            ->post(route('admin.consultations.payment-links', $partialConsultation))
            ->assertRedirect();

        Mail::assertSent(ConsultationPaymentLinkMail::class, 2);
    }

    public function test_admin_can_send_questionnaire_reminder_from_consultation_detail(): void
    {
        $this->seed();
        Mail::fake();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-04')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $consultation))
            ->assertOk()
            ->assertSee('Questionnaire Reminder');

        $this->actingAs($admin)
            ->post(route('admin.consultations.questionnaire-reminder', $consultation))
            ->assertRedirect()
            ->assertSessionHas('status', '4 questionnaire reminder email(s) sent.');

        Mail::assertSent(ConsultationQuestionnaireMail::class, 4);
    }

    public function test_scheduled_reminder_command_sends_payment_and_questionnaire_reminders(): void
    {
        $this->seed();
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-08-26 10:00:00', 'America/Los_Angeles'));

        Consultation::query()->update(['status' => 'cancelled']);

        $paymentConsultation = Consultation::where('booking_number', 'SAMPLE-02')->firstOrFail();
        $paymentConsultation->update([
            'status' => 'payment_pending',
            'payment_status' => 'pending',
            'starts_at' => CarbonImmutable::parse('2026-08-27 09:00:00', 'America/Los_Angeles'),
            'ends_at' => CarbonImmutable::parse('2026-08-27 13:00:00', 'America/Los_Angeles'),
        ]);

        $questionnaireConsultation = Consultation::where('booking_number', 'SAMPLE-04')->firstOrFail();
        $questionnaireConsultation->update([
            'status' => 'scheduled',
            'payment_status' => 'paid',
            'starts_at' => CarbonImmutable::parse('2026-08-28 13:00:00', 'America/Los_Angeles'),
            'ends_at' => CarbonImmutable::parse('2026-08-28 17:00:00', 'America/Los_Angeles'),
        ]);

        $this->artisan('consultations:send-reminders')
            ->expectsOutput('Payment reminders sent: 1')
            ->expectsOutput('Questionnaire reminders sent: 4')
            ->assertSuccessful();

        Mail::assertSent(ConsultationPaymentReminderMail::class, 1);
        Mail::assertSent(ConsultationQuestionnaireMail::class, 4);
    }

    public function test_free_intro_call_shows_zero_payers_in_admin_payment_progress(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-01')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.consultations.index', ['q' => $consultation->booking_number]))
            ->assertOk()
            ->assertSee('0 payers')
            ->assertSee('0 Paid');

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $consultation))
            ->assertOk()
            ->assertSee('Payment Progress')
            ->assertSee('0 payers')
            ->assertSee('0 Paid · 0 Pending');
    }

    public function test_admin_consultation_show_reconciles_pending_converge_payments(): void
    {
        $this->seed();
        Mail::fake();
        config([
            'services.converge.payment_sync_enabled' => true,
            'services.converge.mode' => 'sandbox',
            'services.converge.sandbox_base_url' => 'https://api.demo.convergepay.com',
            'services.converge.account_id' => 'account-id',
            'services.converge.user_id' => 'api-user',
            'services.converge.pin' => 'secret-pin',
        ]);

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-03')->firstOrFail();
        $paymentIds = $consultation->paymentRequests()->where('status', 'pending')->pluck('id');

        // Converge answers each lookup with that payment's own approved transaction, amount and invoice.
        Http::fake([
            'api.demo.convergepay.com/VirtualMerchantDemo/processxml.do' => function ($request) use ($consultation) {
                preg_match('/<ssl_(?:invoice_number|txn_id)>([^<]+)</', $request->data()['xmldata'], $match);
                $payment = $consultation->paymentRequests()->get()->first(fn (PaymentRequest $payment) => in_array(
                    $match[1],
                    [$payment->metadata['invoice_number'] ?? null, $payment->provider_reference, $payment->id],
                    true
                ));

                return Http::response(sprintf(
                    '<txn><ssl_result>0</ssl_result><ssl_result_message>APPROVAL</ssl_result_message><ssl_transaction_type>SALE</ssl_transaction_type><ssl_approval_code>123456</ssl_approval_code><ssl_txn_id>admin-detail-txn-%s</ssl_txn_id><ssl_amount>%s</ssl_amount><ssl_invoice_number>%s</ssl_invoice_number></txn>',
                    $payment->id,
                    number_format($payment->amount_cents / 100, 2, '.', ''),
                    $payment->metadata['invoice_number'] ?? $payment->provider_reference
                ), 200);
            },
        ]);

        $this->assertNotEmpty($paymentIds);

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $consultation))
            ->assertOk();

        foreach ($paymentIds as $paymentId) {
            $this->assertDatabaseHas('payment_requests', [
                'id' => $paymentId,
                'status' => 'paid',
            ]);
            $this->assertDatabaseHas('integration_logs', [
                'loggable_type' => PaymentRequest::class,
                'loggable_id' => $paymentId,
                'provider' => 'converge',
                'action' => 'payment_status_sync',
                'status' => 'paid',
            ]);
        }
    }

    public function test_admin_consultation_detail_shows_other_referral_source_text(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-03')->firstOrFail();
        $consultation->update([
            'referral_source' => 'Other Referral',
            'referral_source_others' => 'Local chamber referral',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $consultation))
            ->assertOk()
            ->assertSee('Referral Source')
            ->assertSee('Local chamber referral')
            ->assertSee('Other Referral');
    }

    public function test_admin_consultation_detail_marks_repeat_free_intro_participants(): void
    {
        $this->seed();
        Mail::fake();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $previous = Consultation::where('booking_number', 'SAMPLE-01')->firstOrFail();
        $nextConsultationTemplate = Consultation::where('booking_number', 'SAMPLE-02')->firstOrFail();
        $previous->update(['status' => 'pending']);

        $current = Consultation::create([
            'booking_number' => 'REPEAT-INTRO-01',
            'consultation_type_id' => $nextConsultationTemplate->consultation_type_id,
            'legal_service_name' => $nextConsultationTemplate->legal_service_name,
            'professional_id' => $nextConsultationTemplate->professional_id,
            'application' => 'socal',
            'status' => 'scheduled',
            'payment_status' => 'paid',
            'consultation_mode' => 'phone',
            'timezone' => 'America/Los_Angeles',
            'starts_at' => $previous->starts_at->copy()->addMonth(),
            'ends_at' => $previous->starts_at->copy()->addMonth()->addMinutes(15),
            'primary_first_name' => 'Avery',
            'primary_last_name' => 'Stone',
            'primary_email' => 'avery.stone@example.com',
            'primary_phone_country' => '+1',
            'primary_phone' => '(555) 010-0100',
            'total_amount_cents' => 0,
            'currency' => 'USD',
        ]);
        $current->participants()->create([
            'first_name' => 'Avery',
            'last_name' => 'Stone',
            'email' => 'avery.stone@example.com',
            'phone_country' => '+1',
            'phone' => '(555) 010-0100',
            'is_primary' => true,
            'scheduling_status' => 'pending',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $current))
            ->assertOk()
            ->assertDontSee('Repeat Intro')
            ->assertDontSee('Previous Free 15-Min Intro Call found');

        $current->participants()->firstOrFail()->update([
            'scheduling_status' => 'scheduled',
            'scheduled_starts_at' => $current->starts_at,
            'scheduled_ends_at' => $current->ends_at,
            'scheduled_timezone' => 'America/Los_Angeles',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $current))
            ->assertOk()
            ->assertDontSee('Repeat Intro')
            ->assertDontSee('Previous Free 15-Min Intro Call found');

        $current->update(['legal_service_name' => $previous->legal_service_name]);

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $current))
            ->assertOk()
            ->assertSee('Repeat Intro')
            ->assertSee('Repeat intro details')
            ->assertSee('Previous Free 15-Min Intro Call found')
            ->assertSee('Pending')
            ->assertSee('Service: '.$previous->legal_service_name)
            ->assertSee('SAMPLE-01');
    }

    public function test_admin_reschedule_is_disabled_for_free_intro_calls(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $freeIntro = Consultation::where('booking_number', 'SAMPLE-01')->firstOrFail();
        $paidConsultation = Consultation::where('booking_number', 'SAMPLE-08')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $freeIntro))
            ->assertOk()
            ->assertDontSee('Reschedule Meeting')
            ->assertDontSee('name="starts_at"', false);

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $paidConsultation))
            ->assertOk()
            ->assertSee('Reschedule Meeting');

        $this->actingAs($admin)
            ->post(route('admin.consultations.reschedule', $freeIntro), [
                'starts_at' => '2026-10-01T09:00',
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'Free 15-Min Intro Call bookings cannot be rescheduled from the admin panel.');
    }

    public function test_admin_can_view_questionnaire_answers_and_download_summary_pdf(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-04')->firstOrFail();
        $participant = $consultation->participants()->firstOrFail();
        $submission = QuestionnaireSubmission::create([
            'consultation_id' => $consultation->id,
            'participant_id' => $participant->id,
            'template_key' => 'socal_party_mediation',
            'template_version' => 1,
            'token' => 'admin-questionnaire-token',
            'status' => 'submitted',
            'answers' => [
                'dispute_summary' => 'Payment disagreement over a contract.',
                'desired_result' => 'Settlement terms everyone can accept.',
            ],
            'agreement_accepted' => true,
            'agreement_accepted_at' => now(),
            'agreement_version' => QuestionnaireTemplateService::AGREEMENT_VERSION,
            'submitted_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $consultation))
            ->assertOk()
            ->assertSee('Questionnaires')
            ->assertSee('Party Mediation Questionnaire')
            ->assertSee('Payment disagreement over a contract.')
            ->assertSee('Agreement Checked')
            ->assertSee(route('admin.consultations.questionnaires.pdf', [$consultation, $submission]))
            ->assertSee(route('admin.consultations.questionnaires.agreement-pdf', [$consultation, $submission]));

        $this->actingAs($admin)
            ->get(route('admin.consultations.questionnaires.pdf', [$consultation, $submission]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($admin)
            ->get(route('admin.consultations.questionnaires.agreement-pdf', [$consultation, $submission]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_admin_hides_pdf_download_until_questionnaire_is_submitted(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-04')->firstOrFail();
        $participant = $consultation->participants()->firstOrFail();
        $submission = QuestionnaireSubmission::create([
            'consultation_id' => $consultation->id,
            'participant_id' => $participant->id,
            'template_key' => 'socal_party_mediation',
            'template_version' => 1,
            'token' => 'pending-admin-questionnaire-token',
            'status' => 'pending',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $consultation))
            ->assertOk()
            ->assertSee('The questionnaire has not been submitted yet.')
            ->assertDontSee(route('admin.consultations.questionnaires.pdf', [$consultation, $submission]))
            ->assertDontSee(route('admin.consultations.questionnaires.agreement-pdf', [$consultation, $submission]));

        $this->actingAs($admin)
            ->get(route('admin.consultations.questionnaires.pdf', [$consultation, $submission]))
            ->assertNotFound();

        $this->actingAs($admin)
            ->get(route('admin.consultations.questionnaires.agreement-pdf', [$consultation, $submission]))
            ->assertNotFound();
    }

    public function test_calendar_can_be_filtered_by_application(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.calendar.index', ['application' => 'legal']))
            ->assertOk()
            ->assertSee('All Applications')
            ->assertSee('Law Office');
    }

    public function test_calendar_shows_offline_outlook_events_alongside_linked_consultations(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-07')->firstOrFail();
        $start = $consultation->starts_at->copy()->startOfMonth()->addDays(2)->setTime(10, 0);
        $detailsUrl = route('admin.consultations.show', $consultation);
        $event = [
            'provider' => 'outlook',
            'starts_at' => $start,
            'ends_at' => $start->copy()->addHour(),
            'is_busy' => true,
        ];
        ExternalCalendarEvent::create($event + [
            'external_id' => 'offline-123',
            'title' => 'Office appointment',
            'metadata' => ['outlook_web_link' => 'https://outlook.example.test/event', 'description' => 'Notes <for review>'],
        ]);
        ExternalCalendarEvent::create($event + [
            'external_id' => 'consultation-'.$consultation->id,
            'title' => 'Duplicate Outlook copy',
        ]);

        $month = ['month' => $start->format('Y-m')];
        config(['services.outlook.show_offline_events' => false]);
        foreach ([$month, $month + ['application' => 'offline']] as $filters) {
            $this->actingAs($admin)->get(route('admin.calendar.index', $filters))
                ->assertOk()
                ->assertSee($detailsUrl)
                ->assertDontSee('Offline Events')
                ->assertDontSee('Office appointment')
                ->assertDontSee('offline-event-details');
        }

        config(['services.outlook.show_offline_events' => true]);
        $this->actingAs($admin)->get(route('admin.calendar.index', $month))
            ->assertOk()
            ->assertSee('Offline Events')
            ->assertSee('Office appointment')
            ->assertSee('aria-controls="offline-event-details"', false)
            ->assertSee('data-event-title="Office appointment"', false)
            ->assertSee('data-event-start="', false)
            ->assertSee('data-event-end="', false)
            ->assertDontSee('data-event-description', false)
            ->assertDontSee('Notes &lt;for review&gt;', false)
            ->assertSee('href="'.$detailsUrl.'"', false)
            ->assertDontSee('https://outlook.example.test/event', false)
            ->assertDontSee('Duplicate Outlook copy');
        $this->get(route('admin.calendar.index', $month + ['application' => 'offline', 'status' => 'cancelled']))
            ->assertOk()
            ->assertSee('Office appointment')
            ->assertDontSee($detailsUrl);
        $this->get(route('admin.calendar.index', $month + ['application' => 'legal']))
            ->assertOk()
            ->assertSee($detailsUrl)
            ->assertDontSee('Office appointment');

        $scopedAdmin = User::factory()->create(['role' => 'admin', 'application' => 'legal']);
        $this->actingAs($scopedAdmin)->get(route('admin.calendar.index', $month + ['application' => 'offline']))
            ->assertOk()
            ->assertSee('Office appointment')
            ->assertDontSee($detailsUrl);

        foreach (['legal', null] as $application) {
            $user = User::factory()->create(['role' => 'user', 'application' => $application]);
            $this->actingAs($user)->get(route('admin.calendar.index', $month + ['application' => 'offline']))
                ->assertOk()
                ->assertSee($detailsUrl)
                ->assertDontSee('Offline Events')
                ->assertDontSee('Office appointment');
        }
    }

    public function test_calendar_can_be_filtered_by_status(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $scheduled = Consultation::query()->firstOrFail();
        $cancelled = Consultation::query()->whereKeyNot($scheduled->getKey())->firstOrFail();
        $month = now()->format('Y-m');

        $scheduled->update([
            'booking_number' => 'FILTER-SCHEDULED-001',
            'status' => 'scheduled',
            'starts_at' => now()->startOfMonth()->addDays(5)->setTime(9, 0),
            'ends_at' => now()->startOfMonth()->addDays(5)->setTime(10, 0),
        ]);
        $cancelled->update([
            'booking_number' => 'FILTER-CANCELLED-001',
            'status' => 'cancelled',
            'starts_at' => now()->startOfMonth()->addDays(6)->setTime(9, 0),
            'ends_at' => now()->startOfMonth()->addDays(6)->setTime(10, 0),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.calendar.index', ['month' => $month, 'status' => 'cancelled']))
            ->assertOk()
            ->assertViewHas('calendarDays', fn ($days) => $days->collapse()->pluck('consultation.booking_number')->all() === ['FILTER-CANCELLED-001']);
    }

    public function test_cancelled_consultation_text_is_struck_out_in_calendar(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::query()->firstOrFail();
        $consultation->update([
            'status' => 'cancelled',
            'starts_at' => now()->startOfMonth()->addDays(5)->setTime(9, 0),
            'ends_at' => now()->startOfMonth()->addDays(5)->setTime(10, 0),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.calendar.index', ['month' => now()->format('Y-m')]))
            ->assertOk()
            ->assertSee('data-consultation-status="cancelled"', false)
            ->assertSee('line-through decoration-2', false);
    }

    public function test_calendar_sync_pushes_future_consultations_and_deletes_stale_outlook_events(): void
    {
        $this->seed();
        config([
            'services.outlook.enabled' => true,
            'services.outlook.tenant_id' => 'tenant-id',
            'services.outlook.client_id' => 'client-id',
            'services.outlook.client_secret' => 'client-secret',
            'services.outlook.login_base_url' => 'https://login.microsoftonline.com',
            'services.outlook.base_url' => 'https://graph.microsoft.com/v1.0',
            'services.outlook.user_id' => 'shared@example.com',
            'services.outlook.calendar_id' => 'shared-calendar',
        ]);

        Consultation::query()->update(['starts_at' => null, 'ends_at' => null]);
        $consultation = Consultation::where('booking_number', 'SAMPLE-08')->firstOrFail();
        $consultation->update([
            'status' => 'scheduled',
            'payment_status' => 'paid',
            'starts_at' => now(config('app.booking_timezone'))->addDays(5)->setTime(10, 0),
            'ends_at' => now(config('app.booking_timezone'))->addDays(5)->setTime(11, 0),
        ]);
        app(QuestionnaireWorkflowService::class)
            ->ensureSubmission($consultation, $consultation->participants()->where('is_primary', true)->firstOrFail())
            ->update([
                'status' => 'submitted',
                'submitted_at' => now(),
            ]);

        ExternalCalendarEvent::create([
            'provider' => 'outlook',
            'external_id' => 'consultation-stale-future',
            'application' => 'legal',
            'title' => 'Stale future consultation',
            'starts_at' => now(config('app.booking_timezone'))->addDays(6)->setTime(10, 0),
            'ends_at' => now(config('app.booking_timezone'))->addDays(6)->setTime(11, 0),
            'is_busy' => true,
            'metadata' => ['outlook_event_id' => 'stale-event-id'],
        ]);

        ExternalCalendarEvent::create([
            'provider' => 'outlook',
            'external_id' => 'socal-stale-busy',
            'application' => 'socal',
            'title' => 'Removed Outlook busy event',
            'starts_at' => now(config('app.booking_timezone'))->addDays(7)->setTime(10, 0),
            'ends_at' => now(config('app.booking_timezone'))->addDays(7)->setTime(11, 0),
            'is_busy' => true,
        ]);

        Http::fake([
            'login.microsoftonline.com/tenant-id/oauth2/v2.0/token' => Http::response(['access_token' => 'graph-token'], 200),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/events/stale-event-id' => Http::response(null, 204),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/calendarView*' => Http::response(['value' => []], 200),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/events' => Http::response([
                'id' => 'future-consultation-outlook-id',
                'webLink' => 'https://outlook.office.com/future-consultation',
            ], 201),
        ]);

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.calendar.sync'))
            ->assertRedirect()
            ->assertSessionHas('status', 'Outlook sync completed. 0 busy event(s) refreshed, 1 future consultation(s) synced, 1 stale consultation event(s) deleted.');

        $this->assertDatabaseHas('external_calendar_events', [
            'provider' => 'outlook',
            'external_id' => 'consultation-'.$consultation->id,
            'application' => $consultation->application,
            'is_busy' => true,
        ]);
        $this->assertDatabaseMissing('external_calendar_events', [
            'provider' => 'outlook',
            'external_id' => 'consultation-stale-future',
        ]);
        $this->assertDatabaseMissing('external_calendar_events', [
            'provider' => 'outlook',
            'external_id' => 'socal-stale-busy',
        ]);
    }

    public function test_calendar_sync_refreshes_paginated_outlook_busy_events_from_shared_calendar(): void
    {
        $this->seed();
        $this->travelTo('2026-08-26 10:00:00');
        config([
            'app.booking_timezone' => 'Asia/Kolkata',
            'services.outlook.enabled' => true,
            'services.outlook.tenant_id' => 'tenant-id',
            'services.outlook.client_id' => 'client-id',
            'services.outlook.client_secret' => 'client-secret',
            'services.outlook.login_base_url' => 'https://login.microsoftonline.com',
            'services.outlook.base_url' => 'https://graph.microsoft.com/v1.0',
            'services.outlook.user_id' => 'shared@example.com',
            'services.outlook.calendar_id' => 'shared-calendar',
        ]);

        ExternalCalendarEvent::create([
            'provider' => 'outlook',
            'external_id' => 'shared-page-two-event',
            'application' => null,
            'title' => 'Old title',
            'starts_at' => '2026-09-04 13:00:00',
            'ends_at' => '2026-09-04 17:00:00',
            'is_busy' => true,
        ]);

        $firstPage = [
            'value' => [],
            '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/page-two',
        ];
        $secondPage = [
            'value' => [[
                'id' => 'shared-page-two-event',
                'subject' => 'Updated Outlook meeting',
                'body' => ['contentType' => 'html', 'content' => '<p>Review &amp; discuss</p><p>Next steps</p>'],
                'showAs' => 'busy',
                'webLink' => 'https://outlook.office.com/updated',
                'start' => [
                    'dateTime' => '2026-09-04T09:00:00',
                    'timeZone' => 'India Standard Time',
                ],
                'end' => [
                    'dateTime' => '2026-09-04T13:00:00',
                    'timeZone' => 'India Standard Time',
                ],
            ]],
        ];

        Http::fake([
            'login.microsoftonline.com/tenant-id/oauth2/v2.0/token' => Http::response(['access_token' => 'graph-token'], 200),
            'graph.microsoft.com/v1.0/page-two?startDateTime=*&endDateTime=*' => Http::response($secondPage, 200),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/calendarView*' => Http::response($firstPage, 200),
        ]);

        app(OutlookCalendarClient::class)->syncCurrentWindow();

        $this->assertArrayNotHasKey('description', ExternalCalendarEvent::where('external_id', 'shared-page-two-event')->firstOrFail()->metadata);

        $this->assertDatabaseHas('external_calendar_events', [
            'provider' => 'outlook',
            'external_id' => 'shared-page-two-event',
            'application' => null,
            'title' => 'Updated Outlook meeting',
            'starts_at' => '2026-09-04 09:00:00',
            'ends_at' => '2026-09-04 13:00:00',
            'is_busy' => true,
        ]);
    }

    public function test_calendar_sync_keeps_only_rolling_next_four_month_window(): void
    {
        $this->seed();
        $this->travelTo('2026-08-26 10:00:00');
        config([
            'app.booking_timezone' => 'Asia/Kolkata',
            'services.outlook.enabled' => true,
            'services.outlook.tenant_id' => 'tenant-id',
            'services.outlook.client_id' => 'client-id',
            'services.outlook.client_secret' => 'client-secret',
            'services.outlook.login_base_url' => 'https://login.microsoftonline.com',
            'services.outlook.base_url' => 'https://graph.microsoft.com/v1.0',
            'services.outlook.user_id' => 'shared@example.com',
            'services.outlook.calendar_id' => 'shared-calendar',
        ]);

        Consultation::query()->update(['starts_at' => null, 'ends_at' => null]);
        $consultation = Consultation::where('booking_number', 'SAMPLE-08')->firstOrFail();
        $consultation->update([
            'status' => 'scheduled',
            'payment_status' => 'paid',
            'starts_at' => '2027-01-10 10:00:00',
            'ends_at' => '2027-01-10 11:00:00',
        ]);
        app(QuestionnaireWorkflowService::class)
            ->ensureSubmission($consultation, $consultation->participants()->where('is_primary', true)->firstOrFail())
            ->update([
                'status' => 'submitted',
                'submitted_at' => now(),
            ]);

        foreach ([
            ['external_id' => 'past-outlook-busy', 'starts_at' => '2026-08-01 10:00:00', 'ends_at' => '2026-08-01 11:00:00'],
            ['external_id' => 'too-far-outlook-busy', 'starts_at' => '2027-01-10 10:00:00', 'ends_at' => '2027-01-10 11:00:00'],
        ] as $event) {
            ExternalCalendarEvent::create($event + [
                'provider' => 'outlook',
                'application' => 'socal',
                'title' => 'Out of window',
                'is_busy' => true,
            ]);
        }

        Http::fake([
            'login.microsoftonline.com/tenant-id/oauth2/v2.0/token' => Http::response(['access_token' => 'graph-token'], 200),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/calendarView*' => Http::response(['value' => []], 200),
        ]);

        $sync = app(OutlookCalendarClient::class)->syncAllConsultations();

        $this->assertSame(0, $sync['synced']);
        foreach (['past-outlook-busy', 'too-far-outlook-busy'] as $externalId) {
            $this->assertDatabaseMissing('external_calendar_events', [
                'provider' => 'outlook',
                'external_id' => $externalId,
            ]);
        }
        $this->assertDatabaseMissing('external_calendar_events', [
            'provider' => 'outlook',
            'external_id' => 'consultation-'.$consultation->id,
        ]);
    }

    public function test_calendar_sync_deletes_marked_outlook_event_when_consultation_and_tracking_are_missing(): void
    {
        config(['services.outlook.sync_owner' => 'admin-panel-tests']);
        config([
            'services.outlook.enabled' => true,
            'services.outlook.tenant_id' => 'tenant-id',
            'services.outlook.client_id' => 'client-id',
            'services.outlook.client_secret' => 'client-secret',
            'services.outlook.login_base_url' => 'https://login.microsoftonline.com',
            'services.outlook.base_url' => 'https://graph.microsoft.com/v1.0',
            'services.outlook.user_id' => 'shared@example.com',
            'services.outlook.calendar_id' => 'shared-calendar',
        ]);

        $missingConsultationId = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';

        Http::fake([
            'login.microsoftonline.com/tenant-id/oauth2/v2.0/token' => Http::response(['access_token' => 'graph-token'], 200),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/calendarView*' => Http::response(['value' => [[
                'id' => 'orphan-application-event',
                'subject' => 'Deleted consultation',
                'showAs' => 'busy',
                'body' => ['content' => 'Consultation booking'],
                'singleValueExtendedProperties' => [[
                    'id' => 'String {66f5a359-4659-4f37-9155-f5af87172f73} Name SMCTrackingId',
                    'value' => 'SMC-CONSULTATION:'.$missingConsultationId.'|owner='.config('services.outlook.sync_owner'),
                ]],
            ]]], 200),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/events/orphan-application-event' => Http::response(null, 204),
        ]);

        app(OutlookCalendarClient::class)->syncCurrentWindow();

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && $request->url() === 'https://graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/events/orphan-application-event');

        $this->assertDatabaseMissing('external_calendar_events', [
            'provider' => 'outlook',
            'external_id' => 'orphan-application-event',
        ]);
    }

    public function test_admin_can_update_consultation_and_payment_statuses_from_detail_page(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-08')->firstOrFail();
        $consultation->update(['payment_status' => 'paid']);
        $consultation->participants()->get()->each(function ($participant) use ($consultation) {
            app(QuestionnaireWorkflowService::class)
                ->ensureSubmission($consultation, $participant)
                ->update([
                    'status' => 'submitted',
                    'submitted_at' => now(),
                    'agreement_accepted' => true,
                    'agreement_accepted_at' => now(),
                ]);
        });
        Mail::fake();

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $consultation))
            ->assertOk()
            ->assertSee('Status Controls')
            ->assertSee('Update Statuses');

        $this->actingAs($admin)
            ->post(route('admin.consultations.statuses', $consultation), [
                'status' => 'completed',
                'payment_status' => 'paid',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Consultation statuses updated.');

        $this->assertDatabaseHas('consultations', [
            'id' => $consultation->id,
            'status' => 'completed',
            'payment_status' => 'paid',
        ]);
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $consultation->id,
            'provider' => 'admin',
            'action' => 'manual_status_update',
            'status' => 'updated',
        ]);
        Mail::assertSent(ConsultationConclusionMail::class, $consultation->participants()->whereNotNull('email')->count());
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $consultation->id,
            'provider' => 'mail',
            'action' => 'manual_conclusion',
            'status' => 'sent',
        ]);
    }

    public function test_admin_marking_payment_paid_triggers_the_questionnaire_email_workflow(): void
    {
        $this->seed();
        Mail::fake();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-08')->firstOrFail();
        $payment = $consultation->paymentRequests()->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.consultations.statuses', $consultation), [
                'status' => 'payment_pending',
                'payment_status' => 'paid',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Consultation statuses updated.');

        $this->assertSame('paid', $payment->refresh()->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame('paid', $consultation->refresh()->status);
        $this->assertSame('paid', $consultation->payment_status);
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => PaymentRequest::class,
            'loggable_id' => $payment->id,
            'provider' => 'admin',
            'action' => 'manual_payment_status_update',
            'status' => 'paid',
        ]);
        Mail::assertSent(ConsultationQuestionnaireMail::class, 1);
        Mail::assertNotSent(ConsultationZoomLinkMail::class);
    }

    public function test_admin_marking_payment_paid_releases_confirmation_when_forms_are_complete(): void
    {
        $this->seed();
        Mail::fake();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-08')->firstOrFail();
        $participant = $consultation->participants()->firstOrFail();
        app(QuestionnaireWorkflowService::class)
            ->ensureSubmission($consultation, $participant)
            ->update([
                'status' => 'submitted',
                'submitted_at' => now(),
            ]);

        $this->actingAs($admin)
            ->post(route('admin.consultations.statuses', $consultation), [
                'status' => 'scheduled',
                'payment_status' => 'paid',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Consultation statuses updated.');

        Mail::assertNotSent(ConsultationQuestionnaireMail::class);
        Mail::assertSent(ConsultationConfirmationMail::class, 1);
    }

    public function test_admin_resaving_inconsistent_paid_consultation_normalizes_status_and_triggers_missing_email(): void
    {
        $this->seed();
        Mail::fake();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-08')->firstOrFail();
        $consultation->update([
            'status' => 'payment_pending',
            'payment_status' => 'paid',
        ]);
        $consultation->paymentRequests()->update([
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.consultations.statuses', $consultation), [
                'status' => 'payment_pending',
                'payment_status' => 'paid',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Consultation statuses updated.');

        $this->assertSame('paid', $consultation->refresh()->status);
        Mail::assertSent(ConsultationQuestionnaireMail::class, 1);
        Mail::assertNotSent(ConsultationZoomLinkMail::class);
    }

    public function test_admin_saving_unchanged_paid_status_does_not_resend_workflow_emails(): void
    {
        $this->seed();
        Mail::fake();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-07')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.consultations.statuses', $consultation), [
                'status' => $consultation->status,
                'payment_status' => $consultation->payment_status,
            ])
            ->assertRedirect();

        Mail::assertNothingSent();
    }

    public function test_cancelling_from_status_controls_deletes_outlook_event_and_manual_sync_cannot_recreate_it(): void
    {
        $this->seed();
        Mail::fake();
        config([
            'services.outlook.enabled' => true,
            'services.outlook.tenant_id' => 'tenant-id',
            'services.outlook.client_id' => 'client-id',
            'services.outlook.client_secret' => 'client-secret',
            'services.outlook.login_base_url' => 'https://login.microsoftonline.com',
            'services.outlook.base_url' => 'https://graph.microsoft.com/v1.0',
            'services.outlook.user_id' => 'shared@example.com',
            'services.outlook.calendar_id' => 'shared-calendar',
        ]);

        Consultation::query()->update(['starts_at' => null, 'ends_at' => null]);
        $consultation = Consultation::where('booking_number', 'SAMPLE-08')->firstOrFail();
        $consultation->update([
            'status' => 'scheduled',
            'starts_at' => now(config('app.booking_timezone'))->addDays(5)->setTime(10, 0),
            'ends_at' => now(config('app.booking_timezone'))->addDays(5)->setTime(11, 0),
        ]);
        ExternalCalendarEvent::create([
            'provider' => 'outlook',
            'external_id' => 'consultation-'.$consultation->id,
            'application' => $consultation->application,
            'title' => 'Cancelled consultation',
            'starts_at' => $consultation->starts_at,
            'ends_at' => $consultation->ends_at,
            'is_busy' => true,
            'metadata' => [
                'consultation_uuid' => $consultation->id,
                'outlook_event_id' => 'cancelled-outlook-event-id',
            ],
        ]);

        Http::fake([
            'login.microsoftonline.com/tenant-id/oauth2/v2.0/token' => Http::response(['access_token' => 'graph-token'], 200),
            'graph.microsoft.com/v1.0/users/*/calendarView*' => Http::response(['value' => []], 200),
            'graph.microsoft.com/v1.0/users/*/events/cancelled-outlook-event-id' => Http::response(null, 204),
        ]);

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $this->actingAs($admin)
            ->post(route('admin.consultations.statuses', $consultation), [
                'status' => 'cancelled',
                'payment_status' => $consultation->payment_status,
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Consultation statuses updated.');

        $this->assertDatabaseMissing('external_calendar_events', [
            'provider' => 'outlook',
            'external_id' => 'consultation-'.$consultation->id,
        ]);
        Mail::assertSent(ConsultationCancellationMail::class, $consultation->participants()->whereNotNull('email')->count());
        Mail::assertSent(ConsultationCancellationMail::class, fn (ConsultationCancellationMail $mail) => $mail->envelope()->subject === 'Your consultation has been cancelled'
            && str_contains($mail->render(), 'Consultation Cancelled')
            && str_contains($mail->render(), 'No further action is required for this booking.'));
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $consultation->id,
            'provider' => 'mail',
            'action' => 'manual_cancellation',
            'status' => 'sent',
        ]);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/events/cancelled-outlook-event-id'));

        $this->actingAs($admin)
            ->post(route('admin.consultations.sync-outlook', $consultation))
            ->assertRedirect()
            ->assertSessionHas('status', 'This consultation is inactive. Its Outlook event was removed.');

        Http::assertNotSent(fn ($request) => $request->method() === 'POST'
            && str_contains($request->url(), 'graph.microsoft.com')
            && str_ends_with($request->url(), '/events'));
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $consultation->id,
            'provider' => 'outlook',
            'action' => 'automatic_cancel_delete',
            'status' => 'deleted',
        ]);
    }

    public function test_admin_can_resend_zoom_meeting_link(): void
    {
        $this->seed();
        Mail::fake();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-04')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $consultation))
            ->assertOk()
            ->assertSee('Resend Zoom Link');

        $this->actingAs($admin)
            ->post(route('admin.consultations.zoom-link', $consultation))
            ->assertRedirect();

        Mail::assertSent(ConsultationZoomLinkMail::class, 4);
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $consultation->id,
            'provider' => 'mail',
            'action' => 'manual_zoom_link',
            'status' => 'sent',
        ]);
    }

    public function test_law_office_reschedule_sends_zoom_email_after_questionnaire_is_complete(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-07-01'));
        $this->seed();
        Mail::fake();

        AppSetting::create([
            'key' => 'admin_new_consultation_notifications',
            'value' => [
                'enabled' => true,
                'emails' => ['owner@example.com'],
            ],
        ]);

        config([
            'services.zoom.enabled' => true,
            'services.zoom.oauth_base_url' => 'https://zoom.test',
            'services.zoom.base_url' => 'https://api.zoom.test/v2',
            'services.zoom.account_id' => 'account-id',
            'services.zoom.client_id' => 'client-id',
            'services.zoom.client_secret' => 'client-secret',
        ]);
        Http::fake([
            'zoom.test/oauth/token' => Http::response(['access_token' => 'zoom-token'], 200),
            'api.zoom.test/v2/users/me/meetings' => Http::response([
                'id' => 'law-office-rescheduled-meeting',
                'join_url' => 'https://zoom.test/j/law-office-rescheduled-meeting',
                'start_url' => 'https://zoom.test/s/law-office-rescheduled-meeting',
            ], 201),
        ]);

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-07')->firstOrFail();
        $participant = $consultation->participants()->where('is_primary', true)->firstOrFail();

        app(QuestionnaireWorkflowService::class)
            ->ensureSubmission($consultation, $participant)
            ->update([
                'status' => 'submitted',
                'submitted_at' => now(),
            ]);

        $this->actingAs($admin)
            ->post(route('admin.consultations.reschedule', $consultation), [
                'starts_at' => '2026-10-08T09:00',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Consultation rescheduled.');

        Mail::assertSent(ConsultationZoomLinkMail::class, fn (ConsultationZoomLinkMail $mail) => $mail->participant->email === 'lena.ortiz@example.com'
            && $mail->isReschedule
            && $mail->envelope()->subject === 'Your rescheduled consultation Zoom meeting link'
            && str_contains($mail->render(), 'Consultation Rescheduled'));
        Mail::assertSent(AdminConsultationRescheduledMail::class, fn (AdminConsultationRescheduledMail $mail) => $mail->hasTo('owner@example.com'));
        $this->assertSame('https://zoom.test/j/law-office-rescheduled-meeting', $consultation->refresh()->zoom_join_url);
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $consultation->id,
            'provider' => 'mail',
            'action' => 'manual_reschedule_zoom_link',
            'status' => 'sent',
        ]);
    }

    public function test_email_activity_uses_distinct_labels_for_each_mail_action(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-04')->firstOrFail();

        foreach ([
            'manual_payment_link' => 'client@example.com',
            'manual_payment_reminder' => 'participant@example.com',
            'manual_zoom_link' => 'zoom@example.com',
            'manual_reschedule_zoom_link' => 'reschedule@example.com',
        ] as $action => $recipient) {
            $consultation->integrationLogs()->create([
                'provider' => 'mail',
                'action' => $action,
                'status' => 'sent',
                'request_payload' => ['recipient' => $recipient],
            ]);
        }

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $consultation))
            ->assertOk()
            ->assertSee('Payment Link')
            ->assertSee('Payment Reminder')
            ->assertSee('Zoom Link')
            ->assertSee('Reschedule Zoom Link')
            ->assertSee('client@example.com')
            ->assertSee('participant@example.com')
            ->assertSee('zoom@example.com')
            ->assertSee('reschedule@example.com');
    }

    public function test_admin_can_view_payment_gateway_failure_details_and_reference(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-03')->firstOrFail();
        $payment = $consultation->paymentRequests()->firstOrFail();
        $otherConsultation = Consultation::where('id', '!=', $consultation->id)
            ->whereHas('paymentRequests')
            ->firstOrFail();
        $otherPayment = $otherConsultation->paymentRequests()->firstOrFail();
        $log = $payment->integrationLogs()->create([
            'provider' => 'converge',
            'action' => 'hosted_payment_session',
            'status' => 'failed',
            'message' => 'Converge rejected the request because the account is not enabled for Hosted Payments.',
        ]);
        $otherLog = $otherPayment->integrationLogs()->create([
            'provider' => 'converge',
            'action' => 'hosted_payment_session',
            'status' => 'failed',
            'message' => 'This failure belongs to another consultation.',
        ]);
        $skippedLookupLog = $payment->integrationLogs()->create([
            'provider' => 'converge',
            'action' => 'payment_status_sync',
            'status' => 'skipped',
            'message' => 'Converge status lookup did not return a final payment status.',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $consultation))
            ->assertOk()
            ->assertSee('Payment Gateway Activity')
            ->assertSee('PAY-'.$log->id)
            ->assertSee('Hosted Payment Session')
            ->assertSee('Converge rejected the request because the account is not enabled for Hosted Payments.')
            ->assertDontSee('PAY-'.$skippedLookupLog->id)
            ->assertDontSee('Converge status lookup did not return a final payment status.')
            ->assertDontSee('PAY-'.$otherLog->id)
            ->assertDontSee('This failure belongs to another consultation.');
    }

    public function test_admin_can_cancel_reschedule_and_regenerate_meeting_link(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-07-01'));
        $this->seed();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $onlineConsultation = Consultation::where('booking_number', 'SAMPLE-04')->firstOrFail();
        $scheduledConsultation = Consultation::where('booking_number', 'SAMPLE-08')->firstOrFail();
        $oldZoomUrl = $onlineConsultation->zoom_join_url;

        config([
            'services.zoom.enabled' => true,
            'services.zoom.oauth_base_url' => 'https://zoom.test',
            'services.zoom.base_url' => 'https://api.zoom.test/v2',
            'services.zoom.account_id' => 'account-id',
            'services.zoom.client_id' => 'client-id',
            'services.zoom.client_secret' => 'client-secret',
        ]);
        Http::fake([
            'zoom.test/oauth/token' => Http::response(['access_token' => 'zoom-token'], 200),
            'api.zoom.test/v2/users/me/meetings' => Http::response([
                'id' => '987654321',
                'join_url' => 'https://zoom.test/j/987654321',
                'start_url' => 'https://zoom.test/s/987654321',
            ], 201),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.consultations.show', $onlineConsultation))
            ->assertOk()
            ->assertSee('Regenerate Meeting Link')
            ->assertSee('Cancel Consultation')
            ->assertSee('Reschedule');

        $this->actingAs($admin)
            ->post(route('admin.consultations.regenerate-zoom', $onlineConsultation))
            ->assertRedirect();

        $this->assertNotSame($oldZoomUrl, $onlineConsultation->refresh()->zoom_join_url);
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $onlineConsultation->id,
            'provider' => 'zoom',
            'action' => 'manual_regenerate_meeting',
            'status' => 'generated',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.consultations.reschedule', $scheduledConsultation), [
                'starts_at' => '2026-10-01T09:00',
            ])
            ->assertRedirect();

        $this->assertSame('2026-10-01 09:00:00', $scheduledConsultation->refresh()->starts_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $scheduledConsultation->id,
            'provider' => 'admin',
            'action' => 'manual_reschedule',
            'status' => 'rescheduled',
        ]);

        $halfDayConsultation = Consultation::where('booking_number', 'SAMPLE-03')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.consultations.reschedule', $halfDayConsultation), [
                'starts_at' => '2026-10-02T13:00',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Consultation rescheduled.');

        $this->assertSame('2026-10-02 13:00:00', $halfDayConsultation->refresh()->starts_at->format('Y-m-d H:i:s'));

        $this->actingAs($admin)
            ->post(route('admin.consultations.reschedule', $halfDayConsultation), [
                'starts_at' => $onlineConsultation->starts_at->format('Y-m-d\TH:i'),
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'This time slot is no longer available. Please choose another slot.');

        $this->assertSame('2026-10-02 13:00:00', $halfDayConsultation->refresh()->starts_at->format('Y-m-d H:i:s'));

        $this->actingAs($admin)
            ->post(route('admin.consultations.cancel', $scheduledConsultation))
            ->assertRedirect();

        $this->assertSame('cancelled', $scheduledConsultation->refresh()->status);
        $this->assertSame('pending', $scheduledConsultation->payment_status);
    }

    public function test_admin_cancel_button_sends_consultation_cancelled_email(): void
    {
        $this->seed();
        Mail::fake();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-08')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.consultations.cancel', $consultation))
            ->assertRedirect()
            ->assertSessionHas('status', 'Consultation cancelled.');

        $this->assertSame('cancelled', $consultation->refresh()->status);
        Mail::assertSent(ConsultationCancellationMail::class, $consultation->participants()->whereNotNull('email')->count());
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $consultation->id,
            'provider' => 'mail',
            'action' => 'manual_cancellation',
            'status' => 'sent',
        ]);
    }

    public function test_cancelling_drafts_does_not_email_participants(): void
    {
        $this->seed();
        config(['queue.default' => 'sync', 'services.outlook.enabled' => false]);
        Mail::fake();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $buttonDraft = Consultation::where('booking_number', 'SAMPLE-06')->firstOrFail();
        $statusDraft = Consultation::where('booking_number', 'SAMPLE-09')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.consultations.cancel', $buttonDraft))
            ->assertRedirect()
            ->assertSessionHas('status', 'Consultation cancelled.');
        $this->post(route('admin.consultations.statuses', $statusDraft), [
            'status' => 'cancelled',
            'payment_status' => 'pending',
        ])->assertRedirect()->assertSessionHas('status', 'Consultation statuses updated.');

        $this->assertSame('cancelled', $buttonDraft->fresh()->status);
        $this->assertSame('cancelled', $statusDraft->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_admin_cancel_returns_before_outlook_and_email_processing(): void
    {
        $this->seed();
        Queue::fake();
        Mail::fake();
        Http::fake();

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-08')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.consultations.cancel', $consultation))
            ->assertRedirect()
            ->assertSessionHas('status', 'Consultation cancelled.');

        $this->assertSame('cancelled', $consultation->refresh()->status);
        Queue::assertPushed(
            ProcessConsultationCancellation::class,
            fn (ProcessConsultationCancellation $job) => $job->consultationId === $consultation->id
        );
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_reschedule_keeps_zoom_update_when_zoom_email_delivery_fails(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-07-01'));
        $this->seed();

        Mail::shouldReceive('to')
            ->andThrow(new \RuntimeException('SMTP failed'));

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-04')->firstOrFail();
        $consultation->participants()->get()->each(function ($participant) use ($consultation) {
            app(QuestionnaireWorkflowService::class)
                ->ensureSubmission($consultation, $participant)
                ->update([
                    'status' => 'submitted',
                    'submitted_at' => now(),
                    'agreement_accepted' => true,
                    'agreement_accepted_at' => now(),
                ]);
        });
        $oldZoomUrl = $consultation->zoom_join_url;

        $this->actingAs($admin)
            ->post(route('admin.consultations.reschedule', $consultation), [
                'starts_at' => '2026-10-05T09:00',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Consultation rescheduled. Zoom link was regenerated, but no Zoom emails were sent.');

        $consultation->refresh();

        $this->assertSame('2026-10-05 09:00:00', $consultation->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('scheduled', $consultation->status);
        $this->assertNotSame($oldZoomUrl, $consultation->zoom_join_url);
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $consultation->id,
            'provider' => 'mail',
            'action' => 'manual_reschedule_zoom_link',
            'status' => 'failed',
        ]);
    }

    public function test_admin_can_sync_consultation_to_outlook(): void
    {
        $this->seed();
        config([
            'services.outlook.enabled' => true,
            'services.outlook.tenant_id' => 'tenant-id',
            'services.outlook.client_id' => 'client-id',
            'services.outlook.client_secret' => 'client-secret',
            'services.outlook.login_base_url' => 'https://login.microsoftonline.com',
            'services.outlook.base_url' => 'https://graph.microsoft.com/v1.0',
            'services.outlook.user_id' => 'shared@example.com',
            'services.outlook.calendar_id' => 'shared-calendar',
        ]);

        Http::fake([
            'login.microsoftonline.com/tenant-id/oauth2/v2.0/token' => Http::response(['access_token' => 'graph-token'], 200),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/events' => Http::response([
                'id' => 'shared-outlook-event-id',
                'webLink' => 'https://outlook.office.com/shared-event',
            ], 201),
        ]);

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-04')->firstOrFail();
        $consultation->participants()->get()->each(function ($participant) use ($consultation) {
            app(QuestionnaireWorkflowService::class)
                ->ensureSubmission($consultation, $participant)
                ->update([
                    'status' => 'submitted',
                    'submitted_at' => now(),
                    'agreement_accepted' => true,
                    'agreement_accepted_at' => now(),
                ]);
        });

        $this->actingAs($admin)
            ->post(route('admin.consultations.sync-outlook', $consultation))
            ->assertRedirect()
            ->assertSessionHas('status', 'This booking was synced to Outlook.');

        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $consultation->id,
            'provider' => 'outlook',
            'action' => 'manual_booking_sync',
            'status' => 'synced',
        ]);
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $consultation->id,
            'provider' => 'outlook',
            'action' => 'manual_booking_sync',
            'request_payload->subject' => $consultation->booking_number.' - '.$consultation->type->name,
            'response_payload->id' => 'shared-outlook-event-id',
        ]);

        $this->assertDatabaseHas('external_calendar_events', [
            'provider' => 'outlook',
            'external_id' => 'consultation-'.$consultation->id,
            'application' => $consultation->application,
            'is_busy' => true,
        ]);
    }

    public function test_outlook_sync_does_not_create_event_for_unpaid_full_day_mediation(): void
    {
        $this->seed();
        config([
            'services.outlook.enabled' => true,
            'services.outlook.tenant_id' => 'tenant-id',
            'services.outlook.client_id' => 'client-id',
            'services.outlook.client_secret' => 'client-secret',
            'services.outlook.login_base_url' => 'https://login.microsoftonline.com',
            'services.outlook.base_url' => 'https://graph.microsoft.com/v1.0',
            'services.outlook.user_id' => 'shared@example.com',
            'services.outlook.calendar_id' => 'shared-calendar',
        ]);

        Consultation::query()->update(['starts_at' => null, 'ends_at' => null]);
        $consultation = Consultation::where('booking_number', 'SAMPLE-05')->firstOrFail();
        $consultation->update([
            'status' => 'payment_pending',
            'payment_status' => 'pending',
            'starts_at' => now(config('app.booking_timezone'))->addDays(5)->setTime(13, 0),
            'ends_at' => now(config('app.booking_timezone'))->addDays(5)->setTime(17, 0),
        ]);

        Http::fake([
            'login.microsoftonline.com/tenant-id/oauth2/v2.0/token' => Http::response(['access_token' => 'graph-token'], 200),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/calendarView*' => Http::response(['value' => []], 200),
            'graph.microsoft.com/v1.0/users/*/calendars/*/events' => Http::response(['id' => 'should-not-be-created'], 201),
        ]);

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.calendar.sync'))
            ->assertRedirect()
            ->assertSessionHas('status', 'Outlook sync completed. 0 busy event(s) refreshed, 0 future consultation(s) synced, 0 stale consultation event(s) deleted.');

        $this->assertDatabaseMissing('external_calendar_events', [
            'provider' => 'outlook',
            'external_id' => 'consultation-'.$consultation->id,
        ]);

        Http::assertNotSent(fn ($request) => $request->method() === 'POST'
            && str_contains($request->url(), 'graph.microsoft.com')
            && str_ends_with($request->url(), '/events'));
    }

    public function test_reschedule_automatically_syncs_consultation_to_outlook_when_enabled(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-07-01'));
        $this->seed();
        config([
            'services.outlook.enabled' => true,
            'services.outlook.tenant_id' => 'tenant-id',
            'services.outlook.client_id' => 'client-id',
            'services.outlook.client_secret' => 'client-secret',
            'services.outlook.login_base_url' => 'https://login.microsoftonline.com',
            'services.outlook.base_url' => 'https://graph.microsoft.com/v1.0',
            'services.outlook.user_id' => 'shared@example.com',
            'services.outlook.calendar_id' => 'shared-calendar',
        ]);

        Http::fake([
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/calendarView*' => Http::response(['value' => []], 200),
            'login.microsoftonline.com/tenant-id/oauth2/v2.0/token' => Http::response(['access_token' => 'graph-token'], 200),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/events' => Http::response([
                'id' => 'rescheduled-shared-outlook-event-id',
                'webLink' => 'https://outlook.office.com/rescheduled-shared-event',
            ], 201),
        ]);

        $admin = User::where('email', 'admin@socal.test')->firstOrFail();
        $consultation = Consultation::where('booking_number', 'SAMPLE-08')->firstOrFail();
        $consultation->update(['payment_status' => 'paid']);
        $consultation->participants()->get()->each(function ($participant) use ($consultation) {
            app(QuestionnaireWorkflowService::class)
                ->ensureSubmission($consultation, $participant)
                ->update([
                    'status' => 'submitted',
                    'submitted_at' => now(),
                    'agreement_accepted' => true,
                    'agreement_accepted_at' => now(),
                ]);
        });

        $this->actingAs($admin)
            ->post(route('admin.consultations.reschedule', $consultation), [
                'starts_at' => '2026-10-01T13:00',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Consultation rescheduled.');

        $this->assertSame('2026-10-01 13:00:00', $consultation->refresh()->starts_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $consultation->id,
            'provider' => 'outlook',
            'action' => 'automatic_reschedule_sync',
            'status' => 'synced',
        ]);
        $this->assertDatabaseHas('integration_logs', [
            'loggable_type' => Consultation::class,
            'loggable_id' => $consultation->id,
            'provider' => 'outlook',
            'action' => 'automatic_reschedule_sync',
            'request_payload->subject' => $consultation->booking_number.' - '.$consultation->type->name,
            'response_payload->id' => 'rescheduled-shared-outlook-event-id',
        ]);
        $this->assertDatabaseHas('external_calendar_events', [
            'provider' => 'outlook',
            'external_id' => 'consultation-'.$consultation->id,
            'application' => $consultation->application,
            'is_busy' => true,
        ]);
    }
}
