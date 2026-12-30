<?php

use App\Http\Controllers\BookingPaymentController;


use App\Http\Controllers\AppointmentController;
use App\Http\Controllers\AppointmentRescheduleController;
use App\Http\Controllers\Admin\AdminAuditController;
use App\Http\Controllers\Admin\AdminBusinessController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminManualPaymentController;
use App\Http\Controllers\Admin\AdminPlanController;
use App\Http\Controllers\Admin\AdminSubscriptionController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\AdminWhatsAppController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BookingRequestController;
use App\Http\Controllers\BookingNotificationController;
use App\Http\Controllers\AutomationController;
use App\Http\Controllers\BlockedTimeController;
use App\Http\Controllers\BusinessSetupController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClinicalRecordController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LegalPageController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\MetaWhatsAppWebhookController;
use App\Http\Controllers\ModuleController;
use App\Http\Controllers\NewPasswordController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\PasswordResetLinkController;
use App\Http\Controllers\ProfessionalController;
use App\Http\Controllers\PublicBookingController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ResourceController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SharingController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\WhatsAppSimulatorController;
use App\Http\Controllers\WhatsAppActivationController;
use App\Http\Controllers\WhatsAppContactCenterController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (! auth()->check()) {
        return view('welcome');
    }

    return auth()->user()->isPlatformAdmin()
        ? redirect()->route('admin.dashboard')
        : redirect()->route('dashboard');
})->name('home');

Route::get('/reservar/{business:slug}', [PublicBookingController::class, 'show'])->name('public-booking.show');
Route::get('/pago-de-reserva/{reference}', [BookingPaymentController::class, 'checkout'])
    ->whereUuid('reference')->middleware('throttle:30,1')->name('booking-payments.checkout');
Route::post('/pagos/mercado-pago/checkout/{reference}', [BookingPaymentController::class, 'openSandboxCheckout'])
    ->whereUuid('reference')->middleware('throttle:30,1')->name('booking-payments.mp.checkout');
Route::post('/webhooks/mercado-pago/pruebas/{account}', [\App\Http\Controllers\MercadoPagoSandboxController::class, 'webhook'])
    ->whereNumber('account')->middleware('throttle:120,1')->name('booking-payments.mp.webhook');
Route::get('/pagos/mercado-pago/estado/{reference}', [BookingPaymentController::class, 'sandboxStatus'])
    ->whereUuid('reference')->middleware('throttle:60,1')->name('booking-payments.mp.status');
Route::post('/pago-de-reserva/{reference}', [BookingPaymentController::class, 'simulate'])
    ->whereUuid('reference')->middleware(['signed', 'throttle:30,1'])->name('booking-payments.simulate');
Route::post('/reservar/{business:slug}', [PublicBookingController::class, 'store'])->name('public-booking.store');
Route::get('/reservar/{business:slug}/solicitud/{bookingRequest}', [PublicBookingController::class, 'requestConfirmation'])->middleware('signed')->name('public-booking.request-confirmation');
Route::get('/reservar/{business:slug}/solicitud/{bookingRequest}/propuesta/confirmar', [PublicBookingController::class, 'confirmProposal'])->middleware('signed')->name('public-booking.proposal.confirm');
Route::get('/reservar/{business:slug}/solicitud/{bookingRequest}/propuesta/rechazar', [PublicBookingController::class, 'rejectProposal'])->middleware('signed')->name('public-booking.proposal.reject');
Route::get('/reservar/{business:slug}/confirmacion/{appointment}', [PublicBookingController::class, 'confirmation'])->whereNumber('appointment')->middleware('signed')->name('public-booking.confirmation');
Route::get('/reservar/{business:slug}/calendario/{appointment}', [\App\Http\Controllers\PublicAppointmentCalendarController::class, 'show'])->whereNumber('appointment')->middleware('signed')->name('public-booking.calendar.show');
Route::get('/reservar/{business:slug}/calendario/{appointment}/descargar', [\App\Http\Controllers\PublicAppointmentCalendarController::class, 'download'])->whereNumber('appointment')->middleware('signed')->name('public-booking.calendar.download');
Route::get('/terminos-y-condiciones', [LegalPageController::class, 'terms'])->name('legal.terms');
Route::get('/politica-de-privacidad', [LegalPageController::class, 'privacy'])->name('legal.privacy');
Route::get('/tratamiento-de-datos', [LegalPageController::class, 'dataProcessing'])->name('legal.data');
Route::get('/webhooks/meta/whatsapp', [MetaWhatsAppWebhookController::class, 'verify'])->name('webhooks.meta.whatsapp.verify');
Route::post('/webhooks/meta/whatsapp', [MetaWhatsAppWebhookController::class, 'receive'])->name('webhooks.meta.whatsapp.receive');

Route::middleware('guest')->group(function () {
    Route::get('/registro', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/registro', [AuthController::class, 'register'])->name('register.store');
    Route::get('/invitacion/{key}', [\App\Http\Controllers\AssistedInvitationController::class, 'show'])->middleware('signed')->name('assisted-invitation.show');
    Route::post('/invitacion/{key}', [\App\Http\Controllers\AssistedInvitationController::class, 'accept'])->middleware(['signed', 'throttle:10,1']);
    Route::get('/invitacion/{key}', [\App\Http\Controllers\AssistedInvitationController::class, 'show'])->middleware('signed')->name('assisted-invitation.show');
    Route::post('/invitacion/{key}', [\App\Http\Controllers\AssistedInvitationController::class, 'accept'])->middleware(['signed', 'throttle:10,1']);
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.store');
    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])->name('password.email');
    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])->name('password.store');
});

Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware('auth')->group(function () {
    Route::prefix('admin')
        ->name('admin.')
        ->middleware('platform.admin')
        ->group(function (): void {
            Route::get('/', AdminDashboardController::class)->name('dashboard');
            Route::get('/businesses', [AdminBusinessController::class, 'index'])->name('businesses.index');
            Route::get('/businesses/{business}', [AdminBusinessController::class, 'show'])->name('businesses.show');
            Route::get('/businesses/{business}/recaudos', [BookingPaymentController::class, 'platform'])->name('booking-payments.edit');
            Route::put('/businesses/{business}/recaudos', [BookingPaymentController::class, 'grant'])->name('booking-payments.grant');
            Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
            Route::post('/users', [AdminUserController::class, 'store'])->name('users.store');
            Route::post('/users/{user}/invitation', [AdminUserController::class, 'resend'])->name('users.invitation');
            Route::post('/users', [AdminUserController::class, 'store'])->name('users.store');
            Route::post('/users/{user}/invitation', [AdminUserController::class, 'resend'])->name('users.invitation');
            Route::get('/subscriptions', [AdminSubscriptionController::class, 'index'])->name('subscriptions.index');
            Route::patch('/subscriptions/{subscription}', [AdminSubscriptionController::class, 'update'])->name('subscriptions.update');
            Route::get('/payments', [AdminManualPaymentController::class, 'index'])->name('payments.index');
            Route::post('/payments', [AdminManualPaymentController::class, 'store'])->name('payments.store');
            Route::get('/plans', [AdminPlanController::class, 'index'])->name('plans.index');
            Route::put('/plans/{plan}/recaudos', [BookingPaymentController::class, 'plan'])->name('booking-payments.plan');
            Route::get('/whatsapp', AdminWhatsAppController::class)->name('whatsapp.index');
            Route::get('/audit', AdminAuditController::class)->name('audit.index');
        });

    Route::get('/empresa/nueva', [BusinessSetupController::class, 'create'])->name('business.create');
    Route::post('/empresa/nueva', [BusinessSetupController::class, 'store'])->name('business.store');

    Route::middleware(['business', 'subscription'])->group(function () {
        Route::get('/mi-jornada', \App\Http\Controllers\WorkCalendarController::class)->name('work-calendar.index');
        Route::get('/disponibilidad', [\App\Http\Controllers\WorkBreakController::class, 'index'])->name('work-breaks.index');
        Route::put('/disponibilidad/profesionales/{professional}', [\App\Http\Controllers\WorkBreakController::class, 'schedule'])->name('work-breaks.schedule');
        Route::post('/disponibilidad/descansos', [\App\Http\Controllers\WorkBreakController::class, 'save'])->name('work-breaks.store');
        Route::put('/disponibilidad/descansos/{workBreak}', [\App\Http\Controllers\WorkBreakController::class, 'save'])->name('work-breaks.update');
        Route::delete('/disponibilidad/descansos/{workBreak}', [\App\Http\Controllers\WorkBreakController::class, 'destroy'])->name('work-breaks.destroy');
        Route::get('/mi-jornada', \App\Http\Controllers\WorkCalendarController::class)->name('work-calendar.index');
        Route::get('/disponibilidad', [\App\Http\Controllers\WorkBreakController::class, 'index'])->name('work-breaks.index');
        Route::post('/disponibilidad/descansos', [\App\Http\Controllers\WorkBreakController::class, 'save'])->name('work-breaks.store');
        Route::put('/disponibilidad/descansos/{workBreak}', [\App\Http\Controllers\WorkBreakController::class, 'save'])->name('work-breaks.update');
        Route::delete('/disponibilidad/descansos/{workBreak}', [\App\Http\Controllers\WorkBreakController::class, 'destroy'])->name('work-breaks.destroy');
        Route::prefix('mi-calendario')->name('google-calendar.')->controller(\App\Http\Controllers\GoogleCalendarController::class)->group(function () {
            Route::get('/', 'show')->name('show');
            Route::post('/conectar', 'connect')->name('connect');
            Route::get('/google/callback', 'callback')->name('callback');
            Route::patch('/', 'preferences')->name('preferences');
            Route::delete('/', 'disconnect')->name('disconnect');
        });
        Route::get('/onboarding/{step?}', [OnboardingController::class, 'show'])->name('onboarding.show');
        Route::post('/onboarding/{step}', [OnboardingController::class, 'store'])->name('onboarding.store');
        Route::get('/dashboard', DashboardController::class)->name('dashboard');
        Route::get('/notificaciones', [BookingNotificationController::class, 'index'])->name('booking-notifications.index');
        Route::patch('/notificaciones', [BookingNotificationController::class, 'readAll'])->name('booking-notifications.read-all');
        Route::patch('/notificaciones/{notification}', [BookingNotificationController::class, 'read'])->whereNumber('notification')->name('booking-notifications.read');
        Route::get('/notificaciones/{notification}', [BookingNotificationController::class, 'show'])->whereNumber('notification')->name('booking-notifications.show');
        Route::get('/agenda/bloqueos/nuevo', [BlockedTimeController::class, 'create'])->name('blocked-times.create');
        Route::post('/agenda/bloqueos', [BlockedTimeController::class, 'store'])->name('blocked-times.store');
        Route::get('/agenda/bloqueos/{blockedTime}', [BlockedTimeController::class, 'show'])->name('blocked-times.show');
        Route::patch('/agenda/{appointment}/reprogramar', [AppointmentRescheduleController::class, 'update'])->name('agenda.reschedule');
        Route::patch('/agenda/{appointment}/pendiente-contacto', [AppointmentRescheduleController::class, 'markContactPending'])->name('agenda.contact-pending');
        Route::patch('/agenda/{appointment}/estado-contacto', [AppointmentRescheduleController::class, 'updateContactStatus'])->name('agenda.contact-status');
        Route::resource('agenda', AppointmentController::class)->parameters(['agenda' => 'appointment'])->except(['show']);
        Route::patch('/solicitudes-reserva/{bookingRequest}/aceptar', [BookingRequestController::class, 'accept'])->name('booking-requests.accept');
        Route::patch('/solicitudes-reserva/{bookingRequest}/proponer', [BookingRequestController::class, 'propose'])->name('booking-requests.propose');
        Route::patch('/solicitudes-reserva/{bookingRequest}/rechazar', [BookingRequestController::class, 'reject'])->name('booking-requests.reject');
        Route::post('/servicios/sugeridos', [ServiceController::class, 'storeSuggestions'])->name('servicios.suggestions.store');
        Route::resource('servicios', ServiceController::class)->except(['show']);
        Route::resource('profesionales', ProfessionalController::class)->except(['show']);
        Route::resource('clientes', ClientController::class);
        Route::get('/modulos/historia-clinica', [ClinicalRecordController::class, 'index'])->name('clinical-records.index');
        Route::prefix('historia-clinica')->name('clinical-records.')->controller(ClinicalRecordController::class)->group(function () {
            Route::get('/nueva', 'create')->name('create');
            Route::get('/pacientes', 'patients')->name('patients');
            Route::post('/pacientes', 'newPatient')->name('patients.store');
            Route::get('/pacientes/{cliente}', 'patientContext')->whereNumber('cliente')->name('patients.context');
            Route::post('/registros', 'save')->name('save');
            Route::get('/plantillas', 'templates')->name('templates');
            Route::post('/plantillas', 'publishTemplate')->name('templates.publish');
            Route::get('/{clinicalChart}', 'show')->whereNumber('clinicalChart')->name('show');
            Route::patch('/{clinicalChart}/tratamientos/{treatment}', 'changeTreatment')->name('treatments.update');
            Route::get('/{clinicalChart}/registros/{clinicalRecord}/editar', 'edit')->name('edit');
            Route::put('/{clinicalChart}/registros/{clinicalRecord}', 'saveDraft')->name('draft.update');
            Route::post('/{clinicalChart}/registros/{clinicalRecord}/adendas', 'addendum')->name('addendum');
        });
        Route::post('/clientes/{cliente}/historia-clinica', [ClinicalRecordController::class, 'save'])->name('clinical-records.store');
        Route::put('/clientes/{cliente}/historia-clinica/{clinicalRecord}', [ClinicalRecordController::class, 'update'])->name('clinical-records.update');
        Route::post('/recursos/sugeridos', [ResourceController::class, 'storeSuggestions'])->name('recursos.suggestions.store');
        Route::resource('recursos', ResourceController::class)->except(['show']);
        Route::get('/configuracion', [SettingsController::class, 'index'])->name('settings.index');
        Route::put('/configuracion/negocio', [SettingsController::class, 'updateBusiness'])->name('settings.business.update');
        Route::put('/configuracion/preferencias', [SettingsController::class, 'updatePreferences'])->name('settings.preferences.update');
        Route::put('/configuracion/whatsapp', [SettingsController::class, 'updateWhatsapp'])->name('settings.whatsapp.update');
        Route::post('/configuracion/sedes', [SettingsController::class, 'storeBranch'])->name('settings.branches.store');
        Route::put('/configuracion/sedes/{branch}', [SettingsController::class, 'updateBranch'])->name('settings.branches.update');
        Route::delete('/configuracion/sedes/{branch}', [SettingsController::class, 'destroyBranch'])->name('settings.branches.destroy');
        Route::post('/configuracion/equipo/invitaciones', [TeamController::class, 'invite'])->name('team.invitations.store');
        Route::patch('/configuracion/equipo/miembros/{member}', [TeamController::class, 'updateMember'])->name('team.members.update');
        Route::patch('/configuracion/equipo/invitaciones/{invitation}/cancelar', [TeamController::class, 'cancelInvitation'])->name('team.invitations.cancel');
        Route::get('/configuracion/horarios', [ScheduleController::class, 'edit'])->name('schedules.edit');
        Route::put('/configuracion/horarios', [ScheduleController::class, 'update'])->name('schedules.update');
        Route::get('/modulos/automatizaciones', [AutomationController::class, 'index'])->name('automations.index');
        Route::post('/modulos/automatizaciones/plantillas', [AutomationController::class, 'storeTemplate'])->name('automations.templates.store');
        Route::put('/modulos/automatizaciones/plantillas/{template}', [AutomationController::class, 'updateTemplate'])->name('automations.templates.update');
        Route::post('/agenda/{appointment}/recordatorios', [AutomationController::class, 'scheduleReminder'])->name('automations.reminders.schedule');
        Route::patch('/recordatorios/{reminder}/enviado', [AutomationController::class, 'markReminderSent'])->name('automations.reminders.sent');
        Route::patch('/recordatorios/{reminder}/omitido', [AutomationController::class, 'skipReminder'])->name('automations.reminders.skip');
        Route::get('/modulos/reportes', ReportController::class)->name('reports.index');
        Route::get('/modulos/pagos-y-recaudos', [BookingPaymentController::class, 'index'])->name('booking-payments.index');
        Route::post('/pagos/mercado-pago/conectar', [\App\Http\Controllers\MercadoPagoSandboxController::class, 'connect'])
            ->middleware('throttle:10,1')->name('booking-payments.mp.connect');
        Route::get('/pagos/mercado-pago/retorno', [\App\Http\Controllers\MercadoPagoSandboxController::class, 'callback'])
            ->middleware('throttle:10,1')->name('booking-payments.mp.callback');
        Route::put('/modulos/pagos-y-recaudos', [BookingPaymentController::class, 'configure'])->name('booking-payments.configure');
        Route::put('/modulos/pagos-y-recaudos/servicios/{service}', [BookingPaymentController::class, 'service'])->name('booking-payments.service');
        Route::post('/modulos/pagos-y-recaudos/{order}/presencial', [BookingPaymentController::class, 'recordInPerson'])
            ->whereNumber('order')->name('booking-payments.in-person');
        Route::get('/modulos/membresia', [MembershipController::class, 'index'])->name('membership.index');
        Route::put('/modulos/membresia', [MembershipController::class, 'update'])->name('membership.update');
        Route::get('/modulos/compartir-reservas', SharingController::class)->name('sharing.index');
        Route::get('/modulos/contacto-whatsapp', WhatsAppContactCenterController::class)->name('whatsapp-contact.index');
        Route::get('/modulos/whatsapp-automatico', [WhatsAppActivationController::class, 'create'])->name('whatsapp-activation.create');
        Route::post('/modulos/whatsapp-automatico', [WhatsAppActivationController::class, 'store'])->name('whatsapp-activation.store');
        Route::get('/modulos/whatsapp-demo', [WhatsAppSimulatorController::class, 'index'])->name('whatsapp-simulator.index');
        Route::post('/modulos/whatsapp-demo', [WhatsAppSimulatorController::class, 'store'])->name('whatsapp-simulator.store');
        Route::post('/modulos/whatsapp-demo/{conversation}/reiniciar', [WhatsAppSimulatorController::class, 'reset'])->name('whatsapp-simulator.reset');
        Route::get('/modulos/{module}', ModuleController::class)->name('modules.show');
    });
});
