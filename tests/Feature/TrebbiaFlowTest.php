<?php

namespace Tests\Feature;

use App\Mail\AppointmentTransactionalNotification;
use App\Models\Appointment;
use App\Models\AppointmentReminder;
use App\Models\AppointmentSlotLock;
use App\Models\BlockedTime;
use App\Models\BookingRequest;
use App\Models\BookingNotification;
use App\Models\Business;
use App\Models\BusinessInvitation;
use App\Models\BusinessSchedule;
use App\Models\BusinessUser;
use App\Models\Client;
use App\Models\ClinicalRecord;
use App\Models\ManualPayment;
use App\Models\Plan;
use App\Models\Professional;
use App\Models\ProfessionalSchedule;
use App\Models\Resource;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppActivationRequest;
use App\Services\BookingEngine;
use App\Services\ConversationManager;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TrebbiaFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_marketing_page_shows_trust_footer_and_legal_links(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Confianza')
            ->assertSee('Tu información y la de tus clientes se maneja con reserva')
            ->assertSee('TREBBIA es desarrollada por GEINAPPS')
            ->assertSee(route('legal.privacy'), false)
            ->assertSee(route('legal.data'), false)
            ->assertSee(route('legal.terms'), false);
    }

    public function test_legal_pages_are_publicly_available(): void
    {
        $this->get(route('legal.terms'))
            ->assertOk()
            ->assertSee('Términos y condiciones')
            ->assertSee('Uso de la plataforma');

        $this->get(route('legal.privacy'))
            ->assertOk()
            ->assertSee('Política de privacidad')
            ->assertSee('Reserva y confidencialidad');

        $this->get(route('legal.data'))
            ->assertOk()
            ->assertSee('Tratamiento de datos')
            ->assertSee('Datos sensibles');
    }

    public function test_user_can_register_create_business_complete_onboarding_and_open_dashboard(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Laura Perez',
            'email' => 'laura@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect(route('business.create'));

        $this->post(route('business.store'), [
            'name' => 'Trebbia Demo',
            'industry' => 'Fisioterapia',
            'email' => 'hola@demo.test',
            'phone' => '3001234567',
            'timezone' => 'America/Bogota',
        ])->assertRedirect(route('onboarding.show', ['step' => 'negocio']));

        $business = Business::first();

        $this->assertNotNull($business);
        $this->assertDatabaseHas('business_users', [
            'business_id' => $business->id,
            'role' => BusinessUser::ROLE_OWNER,
        ]);

        $this->withSession(['business_id' => $business->id])
            ->post(route('onboarding.store', 'negocio'), [
                'name' => 'Trebbia Demo',
                'industry' => 'Fisioterapia',
                'email' => 'hola@demo.test',
                'phone' => '3001234567',
            ])->assertRedirect(route('onboarding.show', ['step' => 'horarios']));

        $this->withSession(['business_id' => $business->id])
            ->post(route('onboarding.store', 'horarios'), [
                'opens_at' => '08:00',
                'closes_at' => '18:00',
                'weekdays' => [1, 2, 3, 4, 5],
            ])->assertRedirect(route('onboarding.show', ['step' => 'servicio']));

        $this->withSession(['business_id' => $business->id])
            ->post(route('onboarding.store', 'servicio'), [
                'name' => 'Consulta inicial',
                'duration_minutes' => 60,
                'price' => 120000,
                'description' => 'Primera valoracion.',
            ])->assertRedirect(route('onboarding.show', ['step' => 'profesional']));

        $this->withSession(['business_id' => $business->id])
            ->post(route('onboarding.store', 'profesional'), [
                'name' => 'Dra. Mora',
                'title' => 'Fisioterapeuta',
                'email' => 'mora@example.com',
                'phone' => '3009876543',
            ])->assertRedirect(route('onboarding.show', ['step' => 'finalizar']));

        $this->withSession(['business_id' => $business->id])
            ->post(route('onboarding.store', 'finalizar'))
            ->assertRedirect(route('dashboard'));

        $this->assertDatabaseHas('businesses', ['id' => $business->id, 'status' => 'active']);
        $this->assertSame(1, Service::where('business_id', $business->id)->count());
        $this->assertSame(1, Professional::where('business_id', $business->id)->count());

        $this->withSession(['business_id' => $business->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Inicio')
            ->assertSee('Servicios activos')
            ->assertSee('Compartir reservas');
    }

    public function test_registration_validation_messages_are_human_readable_in_spanish(): void
    {
        $this->app->setLocale('es');

        $response = $this
            ->from(route('register'))
            ->post(route('register.store'), [
                'name' => 'Yilmar',
                'email' => 'isabellapp.yp@gmail.com',
                'password' => '123',
                'password_confirmation' => '123',
            ]);

        $response
            ->assertRedirect(route('register'))
            ->assertSessionHasErrors('password');

        $message = session('errors')->first('password');

        $this->assertSame('La contrasena debe tener al menos 8 caracteres.', $message);
        $this->assertStringNotContainsString('validation.', $message);
    }

    public function test_authenticated_user_without_business_is_redirected_to_business_creation(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertRedirect(route('business.create'));
    }

    public function test_business_creation_uses_industry_select_options(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('business.create'))
            ->assertOk()
            ->assertSee('Selecciona una opcion')
            ->assertSee('Fisioterapia')
            ->assertSee('Otro');

        $this->post(route('business.store'), [
            'name' => 'Centro Fisio',
            'industry' => 'Fisioterapia',
            'timezone' => 'America/Bogota',
        ])->assertRedirect(route('onboarding.show', ['step' => 'negocio']));

        $this->assertDatabaseHas('businesses', [
            'name' => 'Centro Fisio',
            'industry' => 'Fisioterapia',
        ]);
    }

    public function test_business_creation_allows_other_industry_with_normalized_text(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('business.store'), [
                'name' => 'Foto Studio',
                'industry' => '__other',
                'industry_other' => '  FOTOGRAFIA profesional  ',
                'timezone' => 'America/Bogota',
            ])->assertRedirect(route('onboarding.show', ['step' => 'negocio']));

        $this->assertDatabaseHas('businesses', [
            'name' => 'Foto Studio',
            'industry' => 'Fotografia Profesional',
        ]);
    }

    public function test_onboarding_service_duplicate_returns_validation_instead_of_server_error(): void
    {
        [$user, $business] = $this->tenantUser();

        $business->services()->create([
            'name' => 'Consulta inicial',
            'duration_minutes' => 60,
            'price_cents' => 9000000,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->from(route('onboarding.show', ['step' => 'servicio']))
            ->post(route('onboarding.store', 'servicio'), [
                'name' => 'Consulta inicial',
                'duration_minutes' => 60,
                'price' => 90000,
                'description' => 'Servicio repetido.',
            ])
            ->assertRedirect(route('onboarding.show', ['step' => 'servicio']))
            ->assertSessionHasErrors('name');
    }

    public function test_new_trial_business_can_create_service_from_services_module(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('business.store'), [
                'name' => 'Fisio Nueva',
                'industry' => 'Fisioterapia',
                'email' => 'fisio@example.com',
                'phone' => '3001234567',
                'timezone' => 'America/Bogota',
            ])
            ->assertRedirect(route('onboarding.show', ['step' => 'negocio']));

        $business = Business::where('name', 'Fisio Nueva')->firstOrFail();

        $this->withSession(['business_id' => $business->id])
            ->post(route('servicios.store'), [
                'name' => 'Valoracion fisioterapeutica',
                'duration_minutes' => 60,
                'price' => 90000,
                'description' => 'Primera valoracion del paciente.',
                'is_active' => 1,
            ])
            ->assertRedirect(route('servicios.index'));

        $this->assertDatabaseHas('services', [
            'business_id' => $business->id,
            'name' => 'Valoracion fisioterapeutica',
            'price_cents' => 9000000,
            'is_active' => true,
        ]);
    }

    public function test_service_can_use_price_range_or_price_to_define(): void
    {
        [$user, $business] = $this->tenantUser();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('servicios.store'), [
                'name' => 'Fisioterapia por complejidad',
                'duration_minutes' => 60,
                'price_type' => Service::PRICE_RANGE,
                'price' => 90000,
                'price_max' => 140000,
                'description' => 'El valor cambia segun zona y complejidad.',
                'is_active' => 1,
            ])
            ->assertRedirect(route('servicios.index'));

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('servicios.store'), [
                'name' => 'Valoracion especializada',
                'duration_minutes' => 60,
                'price_type' => Service::PRICE_TO_DEFINE,
                'description' => 'El valor se define despues de revisar el caso.',
                'is_active' => 1,
            ])
            ->assertRedirect(route('servicios.index'));

        $this->assertDatabaseHas('services', [
            'business_id' => $business->id,
            'name' => 'Fisioterapia por complejidad',
            'price_type' => Service::PRICE_RANGE,
            'price_cents' => 9000000,
            'price_max_cents' => 14000000,
        ]);
        $this->assertDatabaseHas('services', [
            'business_id' => $business->id,
            'name' => 'Valoracion especializada',
            'price_type' => Service::PRICE_TO_DEFINE,
            'price_cents' => 0,
            'price_max_cents' => null,
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('servicios.index'))
            ->assertOk()
            ->assertSee('$90.000 - $140.000')
            ->assertSee('Precio a definir');
    }

    public function test_public_booking_shows_flexible_service_price(): void
    {
        [, $business] = $this->tenantUser();
        $business->update(['status' => 'active']);
        $business->settings()->firstOrCreate([])->update([
            'booking_notice_minutes' => 0,
            'public_booking_settings' => ['allow_public_booking' => true],
        ]);
        $service = $business->services()->create([
            'name' => 'Fisioterapia avanzada',
            'duration_minutes' => 60,
            'price_type' => Service::PRICE_RANGE,
            'price_cents' => 9000000,
            'price_max_cents' => 14000000,
            'is_active' => true,
        ]);
        $professional = $business->professionals()->create(['name' => 'Dra. Rango', 'is_active' => true]);
        $service->professionals()->syncWithPivotValues([$professional->id], ['business_id' => $business->id]);
        $this->openWeekday($business, 1);

        $this->get(route('public-booking.show', [
            $business->slug,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'date' => '2026-09-07',
        ]))
            ->assertOk()
            ->assertSee('Fisioterapia avanzada - 60 min - $90.000 - $140.000')
            ->assertSee('Precio:')
            ->assertSee('$90.000 - $140.000');
    }

    public function test_dashboard_shows_operational_ok_state_when_there_are_no_pending_actions(): void
    {
        [$user, $business] = $this->tenantUser();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Configuracion guiada')
            ->assertSee('Siguiente mejor accion')
            ->assertSee('Estado de hoy')
            ->assertSee('Todo en orden')
            ->assertSee('Agenda de hoy');
    }

    public function test_dashboard_guided_setup_points_to_next_missing_commercial_step(): void
    {
        [$user, $business] = $this->tenantUser();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Configuracion inicial en progreso')
            ->assertSee('Crear servicios');

        $service = $business->services()->create([
            'name' => 'Consulta inicial',
            'duration_minutes' => 60,
            'price_cents' => 9000000,
            'is_active' => true,
        ]);
        $professional = $business->professionals()->create([
            'name' => 'Laura Agenda',
            'is_active' => true,
        ]);
        $service->professionals()->syncWithPivotValues([$professional->id], ['business_id' => $business->id]);
        $this->openWeekday($business, 1);
        $business->settings()->firstOrCreate([])->update([
            'public_booking_settings' => ['allow_public_booking' => true],
            'whatsapp_settings' => [
                'enabled' => true,
                'phone' => '573113302090',
                'entry_message' => 'Hola, quiero agendar una cita',
            ],
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Casi listo para salir a vender')
            ->assertSee('Prueba de reserva')
            ->assertSee('Crear prueba');
    }

    public function test_dashboard_and_agenda_surface_pending_booking_requests_as_attention(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update(['booking_notice_minutes' => 0]);
        $service = $business->services()->create(['name' => 'Valoracion inicial', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Laura Agenda', 'is_active' => true]);
        $client = $business->clients()->create(['name' => 'Maria Pendiente', 'is_active' => true]);
        $requestStart = now($business->timezone)->addDay()->setTime(10, 0);
        $this->openWeekday($business, $requestStart->dayOfWeekIso);

        app(BookingEngine::class)->createBookingRequest($business, [
            'client_id' => $client->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => $requestStart,
            'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
            'source_reference' => 'public:attention-test',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Requiere tu atencion')
            ->assertSee('Maria Pendiente')
            ->assertSee('Solicitudes pendientes');

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('agenda.index'))
            ->assertOk()
            ->assertSee('Centro de atencion')
            ->assertSee('Requiere atencion')
            ->assertSee('Maria Pendiente');
    }

    public function test_core_records_are_created_inside_the_active_business(): void
    {
        [$user, $business] = $this->tenantUser();

        $this->actingAs($user)->withSession(['business_id' => $business->id]);

        $this->post(route('servicios.store'), [
            'name' => 'Terapia manual',
            'duration_minutes' => 45,
            'price' => 90000,
            'is_active' => 1,
        ])->assertRedirect(route('servicios.index'));

        $this->post(route('clientes.store'), [
            'name' => 'Ana Ruiz',
            'email' => 'ana@example.com',
            'phone' => '3001112233',
        ])->assertRedirect(route('clientes.index'));

        $this->post(route('profesionales.store'), [
            'name' => 'Carlos Rios',
            'title' => 'Terapeuta',
            'branch_id' => $business->branches()->first()->id,
            'is_active' => 1,
        ])->assertRedirect(route('profesionales.index'));

        $this->post(route('recursos.store'), [
            'name' => 'Consultorio 1',
            'type' => 'Sala',
            'branch_id' => $business->branches()->first()->id,
            'is_active' => 1,
        ])->assertRedirect(route('recursos.index'));

        $this->assertSame(1, Service::where('business_id', $business->id)->count());
        $this->assertSame(1, Client::where('business_id', $business->id)->count());
        $this->assertSame(1, Professional::where('business_id', $business->id)->count());
        $this->assertSame(1, Resource::where('business_id', $business->id)->count());
    }

    public function test_user_cannot_edit_records_from_another_business(): void
    {
        [$user, $business] = $this->tenantUser();
        [$otherUser, $otherBusiness] = $this->tenantUser('Other Clinic', 'other@example.com');
        $service = $otherBusiness->services()->create([
            'name' => 'Servicio privado',
            'duration_minutes' => 60,
            'price_cents' => 50000,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('servicios.edit', $service))
            ->assertNotFound();

        $this->actingAs($otherUser)
            ->withSession(['business_id' => $otherBusiness->id])
            ->get(route('servicios.edit', $service))
            ->assertOk();
    }

    public function test_resource_suggestions_match_business_industry_and_can_be_created_in_bulk(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->update(['industry' => 'Fisioterapia']);
        $branch = $business->branches()->firstOrFail();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('recursos.index'))
            ->assertOk()
            ->assertSee('Consultorio fisioterapia 1')
            ->assertSee('Camilla 1')
            ->assertSee('Equipo de electroterapia');

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('recursos.suggestions.store'), [
                'branch_id' => $branch->id,
                'resources' => [
                    ['name' => 'Consultorio fisioterapia 1', 'type' => 'Consultorio', 'selected' => 1],
                    ['name' => 'Camilla 1', 'type' => 'Equipo', 'selected' => 1],
                    ['name' => 'Camilla 2', 'type' => 'Equipo', 'selected' => 0],
                ],
            ])->assertRedirect(route('recursos.index'));

        $this->assertDatabaseHas('resources', [
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'name' => 'Consultorio fisioterapia 1',
            'type' => 'Consultorio',
        ]);
        $this->assertDatabaseHas('resources', [
            'business_id' => $business->id,
            'name' => 'Camilla 1',
        ]);
        $this->assertDatabaseMissing('resources', [
            'business_id' => $business->id,
            'name' => 'Camilla 2',
        ]);
    }

    public function test_resource_suggestion_bulk_creation_skips_existing_names(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->resources()->create(['name' => 'Sala 1', 'type' => 'Sala', 'is_active' => true]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('recursos.suggestions.store'), [
                'resources' => [
                    ['name' => 'Sala 1', 'type' => 'Sala', 'selected' => 1],
                    ['name' => 'Consultorio 1', 'type' => 'Consultorio', 'selected' => 1],
                ],
            ])->assertRedirect(route('recursos.index'));

        $this->assertSame(1, Resource::where('business_id', $business->id)->where('name', 'Sala 1')->count());
        $this->assertDatabaseHas('resources', [
            'business_id' => $business->id,
            'name' => 'Consultorio 1',
        ]);
    }

    public function test_service_suggestions_match_business_industry_and_can_be_created_in_bulk(): void
    {
        [$user, $business] = $this->tenantUser('Fisio Demo', 'fisio@example.com');
        $business->update(['industry' => 'Fisioterapia']);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('servicios.index'))
            ->assertOk()
            ->assertSee('Sugeridos para Fisioterapia')
            ->assertSee('Valoracion inicial')
            ->assertSee('Rehabilitacion deportiva');

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('servicios.suggestions.store'), [
                'services' => [
                    [
                        'name' => 'Valoracion inicial',
                        'duration_minutes' => 60,
                        'price' => 90000,
                        'description' => 'Evaluacion inicial.',
                        'selected' => 1,
                    ],
                    [
                        'name' => 'Rehabilitacion deportiva',
                        'duration_minutes' => 60,
                        'price' => 95000,
                        'description' => 'Recuperacion deportiva.',
                        'selected' => 1,
                    ],
                ],
            ])->assertRedirect(route('servicios.index'));

        $this->assertDatabaseHas('services', [
            'business_id' => $business->id,
            'name' => 'Valoracion inicial',
            'duration_minutes' => 60,
            'price_cents' => 9000000,
            'is_active' => true,
        ]);
        $this->assertSame(2, Service::where('business_id', $business->id)->count());
    }

    public function test_service_suggestion_bulk_creation_skips_existing_names(): void
    {
        [$user, $business] = $this->tenantUser('Barber Demo', 'barber@example.com');
        $business->update(['industry' => 'Barberia']);
        $business->services()->create([
            'name' => 'Corte clasico',
            'duration_minutes' => 30,
            'price_cents' => 3500000,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('servicios.suggestions.store'), [
                'services' => [
                    [
                        'name' => 'Corte clasico',
                        'duration_minutes' => 30,
                        'price' => 35000,
                        'description' => 'Corte existente.',
                        'selected' => 1,
                    ],
                ],
            ])->assertRedirect(route('servicios.index'));

        $this->assertSame(1, Service::where('business_id', $business->id)->where('name', 'Corte clasico')->count());
    }

    public function test_service_suggestion_bulk_creation_restores_archived_names(): void
    {
        [$user, $business] = $this->tenantUser('Fisio Archivada', 'archivada@example.com');
        $business->update(['industry' => 'Fisioterapia']);
        $service = $business->services()->create([
            'name' => 'Valoracion inicial',
            'duration_minutes' => 45,
            'price_cents' => 7000000,
            'description' => 'Servicio anterior.',
            'is_active' => false,
        ]);
        $service->delete();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('servicios.suggestions.store'), [
                'services' => [
                    [
                        'name' => 'Valoracion inicial',
                        'duration_minutes' => 60,
                        'price' => 90000,
                        'description' => 'Evaluacion inicial.',
                        'selected' => 1,
                    ],
                ],
            ])->assertRedirect(route('servicios.index'));

        $this->assertDatabaseHas('services', [
            'business_id' => $business->id,
            'name' => 'Valoracion inicial',
            'duration_minutes' => 60,
            'price_cents' => 9000000,
            'description' => 'Evaluacion inicial.',
            'is_active' => true,
            'deleted_at' => null,
        ]);
        $this->assertSame(1, Service::withTrashed()->where('business_id', $business->id)->where('name', 'Valoracion inicial')->count());
    }

    public function test_client_profile_shows_contact_status_and_appointment_history(): void
    {
        [$user, $business] = $this->tenantUser();
        $client = $business->clients()->create([
            'name' => 'Ana Ruiz',
            'email' => 'ana@example.com',
            'phone' => '3001112233',
            'document_number' => 'CC123',
            'birthdate' => '1990-05-10',
            'notes' => 'Prefiere citas en la manana.',
            'is_active' => true,
        ]);
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);

        $business->appointments()->create([
            'client_id' => $client->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => now()->addDay()->setTime(9, 0),
            'ends_at' => now()->addDay()->setTime(10, 0),
            'status' => 'confirmed',
            'notes' => 'Traer examenes.',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('clientes.show', $client))
            ->assertOk()
            ->assertSee('Ficha')
            ->assertSee('CC123')
            ->assertSee('Prefiere citas en la manana.')
            ->assertSee('Proxima cita')
            ->assertSee('Historial de citas')
            ->assertSee('Consulta')
            ->assertSee('Dra. Mora')
            ->assertSee('Confirmada');
    }

    public function test_clinical_history_can_be_created_from_client_profile(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->update(['industry' => 'Fisioterapia']);
        $client = $business->clients()->create([
            'name' => 'Ana Ruiz',
            'email' => 'ana@example.com',
            'is_active' => true,
        ]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true, 'user_id' => $user->id]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('clientes.show', $client))
            ->assertOk()
            ->assertSee('Nueva historia clínica');

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('clinical-records.store', $client), [
                'record_date' => '2026-09-04',
                'professional_id' => $professional->id,
                'reason_for_visit' => 'Dolor lumbar',
                'diagnosis' => 'Contractura muscular lumbar.',
                'pain_scale' => 6,
                'subjective' => 'Dolor al estar sentado por largos periodos.',
                'objective' => 'Limitacion leve de movilidad.',
                'treatment_plan' => 'Terapia manual y ejercicios guiados.',
                'evolution' => 'Primera valoracion.',
                'recommendations' => 'Pausas activas cada dos horas.',
                'next_steps' => 'Control en una semana.',
                'status' => ClinicalRecord::STATUS_FINAL,
            ])->assertRedirect();

        $this->assertDatabaseHas('clinical_records', [
            'business_id' => $business->id,
            'client_id' => $client->id,
            'professional_id' => $professional->id,
            'reason_for_visit' => 'Dolor lumbar',
            'pain_scale' => 6,
            'status' => ClinicalRecord::STATUS_FINAL,
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('clinical-records.index'))
            ->assertOk()
            ->assertSee('Buscar expediente')
            ->assertDontSee('Dolor lumbar')
            ->assertSee('Ana Ruiz');

        $record = ClinicalRecord::where('client_id', $client->id)->firstOrFail();
        $chart = \App\Models\ClinicalChart::findOrFail($record->clinical_chart_id);
        $this->get(route('clinical-records.show', $chart))->assertOk()->assertSee('Dolor lumbar');
        $this->put(route('clinical-records.update', [$client, $record]), [
            'record_date' => '2026-09-04', 'status' => 'draft', 'reason_for_visit' => 'Cambio indebido',
        ])->assertStatus(409);
        $this->post(route('clinical-records.addendum', [$chart, $record]), ['evolution' => 'Aclaración del profesional'])
            ->assertRedirect(route('clinical-records.show', $chart));
        $this->assertSame('Dolor lumbar', $record->fresh()->reason_for_visit);
        $this->assertDatabaseHas('clinical_records', ['original_record_id' => $record->id, 'status' => 'final']);
        $this->assertDatabaseHas('clinical_audit_events', ['actor_id' => $user->id, 'action' => 'addendum_created']);
    }

    public function test_clinical_form_submission_without_a_button_value_saves_a_draft(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->update(['industry' => 'Fisioterapia']);
        $business->professionals()->create(['name' => 'Profesional de prueba', 'is_active' => true, 'user_id' => $user->id]);
        $client = $business->clients()->create(['name' => 'Paciente de prueba', 'is_active' => true]);
        $payload = ['client_id' => $client->id, 'record_date' => '2026-12-22', 'reason_for_visit' => 'Valoración'];

        $this->withSession(['business_id' => $business->id])
            ->post(route('clinical-records.save'), $payload)->assertRedirect();

        $record = ClinicalRecord::where('client_id', $client->id)->sole();
        $this->assertSame(ClinicalRecord::STATUS_DRAFT, $record->status);
        $this->assertNull($record->finalized_at);
        $route = route('clinical-records.draft.update', [$record->clinical_chart_id, $record]);
        $this->put($route, array_replace($payload, ['reason_for_visit' => 'Valoración actualizada', 'schedule_next' => 1]))
            ->assertRedirect(route('clinical-records.show', $record->clinical_chart_id));
        $this->assertSame('Valoración actualizada', $record->fresh()->reason_for_visit);
        $this->assertSame(ClinicalRecord::STATUS_DRAFT, $record->fresh()->status);
        $this->assertNull($record->fresh()->finalized_at);
    }

    public function test_clinical_autosave_prevents_duplicates_and_stale_writes(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->update(['industry' => 'Fisioterapia']);
        $business->professionals()->create(['name' => 'Profesional', 'is_active' => true, 'user_id' => $user->id]);
        $client = $business->clients()->create(['name' => 'Paciente', 'is_active' => true]);
        $payload = ['client_id' => $client->id, 'record_date' => '2026-12-22', 'reason_for_visit' => 'Valoración',
            'draft_key' => (string) \Illuminate\Support\Str::uuid(), 'status' => 'draft'];
        $this->withSession(['business_id' => $business->id]);
        $draft = $this->postJson(route('clinical-records.save'), $payload)->assertOk()->assertJsonPath('revision', 0)->json();
        $this->postJson(route('clinical-records.save'), $payload)->assertConflict();
        $this->putJson($draft['action'], $payload + ['draft_revision' => 0])->assertOk()->assertJsonPath('revision', 1);
        $this->putJson($draft['action'], array_replace($payload, ['status' => 'final', 'draft_revision' => 0]))->assertConflict();
        $this->assertDatabaseCount('clinical_records', 1);
        $this->assertDatabaseHas('clinical_records', ['status' => 'draft', 'draft_revision' => 1]);
        $this->put($draft['action'], array_replace($payload, ['status' => 'final', 'draft_revision' => 1]))->assertRedirect();
        $this->assertDatabaseHas('clinical_records', ['status' => 'final']);
    }

    public function test_clinical_chart_requires_an_explicit_patient_grant(): void
    {
        [$owner, $business] = $this->tenantUser();
        $business->update(['industry' => 'Fisioterapia']);
        $clinician = User::factory()->create();
        $business->users()->attach($clinician, ['role' => 'professional', 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Profesional', 'is_active' => true, 'user_id' => $clinician->id]);
        $patient = $business->clients()->create(['name' => 'Ana Ruiz', 'is_active' => true]);
        $chart = \App\Models\ClinicalChart::create(['client_id' => $patient->id, 'business_id' => $business->id, 'number' => 1]);
        $chart->professionals()->attach($professional->id, ['user_id' => $clinician->id]);

        $this->actingAs($owner)->withSession(['business_id' => $business->id])
            ->get(route('clinical-records.show', $chart))->assertForbidden();
        $this->actingAs($clinician)->get(route('clinical-records.show', $chart))->assertOk();
        $professional->update(['user_id' => $owner->id]);
        $this->actingAs($owner)->get(route('clinical-records.show', $chart))->assertNotFound();
    }

    public function test_clinical_workflow_preserves_template_versions_and_local_appointment_time(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->update(['industry' => 'Fisioterapia']);
        $professional = $business->professionals()->create(['name' => 'Fisioterapeuta', 'is_active' => true, 'user_id' => $user->id]);
        $this->withSession(['business_id' => $business->id]);
        $this->get(route('clinical-records.create'))->assertOk()->assertSee('Goniometría');
        $this->get(route('clinical-records.templates'))->assertOk();
        $client = $this->postJson(route('clinical-records.patients.store'), [
            'name' => 'Paciente Ficticio', 'document_number' => 'DEMO-01',
        ])->assertCreated()->json('id');
        $this->postJson(route('clinical-records.patients.store'), [
            'name' => 'Paciente duplicado', 'document_number' => 'DEMO-01',
        ])->assertUnprocessable();
        $this->getJson(route('clinical-records.patients', ['q' => 'DEMO-01']))->assertOk()->assertJsonCount(1);
        $service = $business->services()->create(['name' => 'Rehabilitación', 'duration_minutes' => 60, 'is_active' => true]);
        $appointment = $business->appointments()->create([
            'client_id' => $client, 'professional_id' => $professional->id, 'service_id' => $service->id,
            'starts_at' => '2026-12-16 21:30:00', 'ends_at' => '2026-12-16 22:30:00', 'status' => 'confirmed',
        ]);
        $this->get(route('agenda.edit', $appointment))->assertOk()->assertSee('Iniciar atención');
        $this->get(route('clinical-records.create', ['appointment_id' => $appointment->id]))
            ->assertOk()->assertSee('16/12/2026 21:30');

        $publish = fn (string $label) => $this->post(route('clinical-records.templates.publish'), [
            'kind' => 'initial', 'fields' => [['label' => $label, 'type' => 'number', 'required' => true]],
        ])->assertRedirect();
        $publish('Movilidad inicial');
        $base = ['client_id' => $client, 'appointment_id' => $appointment->id, 'record_date' => '2026-12-16', 'kind' => 'initial'];
        $this->postJson(route('clinical-records.save'), $base + ['status' => 'final'])
            ->assertUnprocessable()->assertJsonValidationErrors('answers.field_1');
        $this->post(route('clinical-records.save'), $base + [
            'status' => 'draft', 'treatment_name' => 'Rodilla', 'specialty' => 'Fisioterapia', 'planned_sessions' => 8,
        ])->assertRedirect();
        $draft = ClinicalRecord::where('client_id', $client)->firstOrFail();
        $chart = \App\Models\ClinicalChart::findOrFail($draft->clinical_chart_id);
        $publish('Medición revisada');
        $this->get(route('clinical-records.edit', [$chart, $draft]))->assertOk()
            ->assertSee('Movilidad inicial')->assertDontSee('Medición revisada');
        $this->put(route('clinical-records.draft.update', [$chart, $draft]), $base + [
            'status' => 'final', 'answers' => ['field_1' => '45'], 'schedule_next' => 1,
        ])->assertRedirect(route('agenda.create', ['client_id' => $client]));
        $this->post(route('clinical-records.save'), [
            'client_id' => $client, 'record_date' => '2026-12-17', 'status' => 'final',
            'treatment_name' => 'Hombro', 'specialty' => 'Fisioterapia', 'answers' => ['field_1' => '30'],
        ])->assertRedirect(route('clinical-records.show', $chart));
        $this->assertDatabaseCount('clinical_charts', 1);
        $this->assertDatabaseCount('clinical_treatments', 2);
        $this->assertDatabaseCount('clinical_template_versions', 2);
        $this->assertSame('Movilidad inicial', $draft->fresh()->template_schema[0]['label']);
        $this->get(route('clinical-records.show', $chart))->assertOk()->assertSee('Movilidad inicial')->assertSee('Medición revisada');
    }

    public function test_clinical_history_cannot_be_created_for_another_business_client(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->update(['industry' => 'Fisioterapia']);
        [, $otherBusiness] = $this->tenantUser('Other Clinic', 'other-clinic@example.com');
        $client = $otherBusiness->clients()->create(['name' => 'Paciente Privado']);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('clinical-records.store', $client), [
                'record_date' => '2026-09-04',
                'reason_for_visit' => 'Consulta privada',
                'status' => ClinicalRecord::STATUS_DRAFT,
            ])->assertNotFound();

        $this->assertDatabaseMissing('clinical_records', [
            'business_id' => $otherBusiness->id,
            'client_id' => $client->id,
            'reason_for_visit' => 'Consulta privada',
        ]);
    }

    public function test_clinical_backfill_preserves_legacy_notes_and_can_be_retried(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->update(['industry' => 'Fisioterapia']);
        $patient = $business->clients()->create(['name' => 'Paciente archivado']);
        $patient->delete();
        $record = ClinicalRecord::create([
            'business_id' => $business->id, 'client_id' => $patient->id, 'record_date' => '2026-09-01',
            'status' => 'final', 'evolution' => 'Texto histórico',
        ]);
        $migration = require database_path('migrations/2026_12_16_000300_link_existing_clinical_records.php');
        $migration->up();
        $migration->up();
        $record->refresh();
        $chart = \App\Models\ClinicalChart::findOrFail($record->clinical_chart_id);
        $this->assertSame('HC-000001', $chart->identifier());
        $this->assertSame('Texto histórico', $record->evolution);
        $this->assertSame('2026-09-01', $record->record_date->toDateString());
        $this->assertNull($record->author_id);
        $this->assertNull($record->clinical_treatment_id);
        $this->assertDatabaseCount('clinical_charts', 1);
        $this->assertDatabaseCount('clinical_chart_professional', 0);
        $this->assertTrue($chart->client->trashed());
    }

    public function test_clinical_history_is_hidden_for_non_health_businesses(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->update(['industry' => 'Barberia']);
        $client = $business->clients()->create(['name' => 'Cliente Barberia', 'is_active' => true]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Historia clinica');

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('clientes.show', $client))
            ->assertOk()
            ->assertDontSee('Historia clinica')
            ->assertDontSee('Dolor 0-10');

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('clinical-records.index'))
            ->assertNotFound();
    }

    public function test_clients_can_be_filtered_by_document_and_status(): void
    {
        [$user, $business] = $this->tenantUser();

        $business->clients()->create([
            'name' => 'Ana Ruiz',
            'document_number' => 'CC123',
            'is_active' => true,
        ]);
        $business->clients()->create([
            'name' => 'Luis Pena',
            'document_number' => 'CC999',
            'is_active' => false,
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('clientes.index', ['q' => 'CC999', 'status' => 'inactive']))
            ->assertOk()
            ->assertSee('Luis Pena')
            ->assertDontSee('Ana Ruiz');
    }

    public function test_user_cannot_view_client_from_another_business(): void
    {
        [$user, $business] = $this->tenantUser();
        [, $otherBusiness] = $this->tenantUser('Other CRM', 'crm-owner@example.com');
        $client = $otherBusiness->clients()->create(['name' => 'Cliente Privado']);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('clientes.show', $client))
            ->assertNotFound();
    }

    public function test_business_schedule_can_be_updated(): void
    {
        [$user, $business] = $this->tenantUser();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->put(route('schedules.update'), [
                'schedule' => [
                    1 => ['opens_at' => '08:00:00', 'closes_at' => '17:00:00', 'is_closed' => 0],
                    2 => ['opens_at' => '08:00', 'closes_at' => '17:00', 'is_closed' => 0],
                    3 => ['opens_at' => '08:00', 'closes_at' => '17:00', 'is_closed' => 0],
                    4 => ['opens_at' => '08:00', 'closes_at' => '17:00', 'is_closed' => 0],
                    5 => ['opens_at' => '08:00', 'closes_at' => '17:00', 'is_closed' => 0],
                    6 => ['opens_at' => null, 'closes_at' => null, 'is_closed' => 1],
                    7 => ['opens_at' => null, 'closes_at' => null, 'is_closed' => 1],
                ],
            ])->assertRedirect(route('schedules.edit'));

        $this->assertSame(7, BusinessSchedule::where('business_id', $business->id)->count());
        $this->assertDatabaseHas('business_schedules', [
            'business_id' => $business->id,
            'weekday' => 1,
            'opens_at' => '08:00',
            'closes_at' => '17:00',
            'is_closed' => false,
        ]);
        $this->assertDatabaseHas('business_schedules', [
            'business_id' => $business->id,
            'weekday' => 6,
            'is_closed' => true,
        ]);
    }

    public function test_business_schedule_validation_uses_readable_day_labels(): void
    {
        [$user, $business] = $this->tenantUser();

        $response = $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->from(route('schedules.edit'))
            ->put(route('schedules.update'), [
                'schedule' => [
                    1 => ['opens_at' => 'bad', 'closes_at' => '17:00', 'is_closed' => 0],
                ],
            ]);

        $response->assertRedirect(route('schedules.edit'))
            ->assertSessionHasErrors('schedule.1.opens_at');

        $message = session('errors')->first('schedule.1.opens_at');

        $this->assertStringContainsString('Lunes - hora de apertura', $message);
        $this->assertStringContainsString('hora valida', $message);
        $this->assertStringNotContainsString('schedule.1.opens_at', $message);
        $this->assertStringNotContainsString('formato H:i', $message);
    }

    public function test_an_invalid_day_does_not_partially_update_business_hours(): void
    {
        [$user, $business] = $this->tenantUser();
        $this->openWeekday($business, 1);
        $this->openWeekday($business, 2);
        $schedule = array_fill(1, 7, ['is_closed' => 1]);
        $schedule[1] = ['opens_at' => '10:00', 'closes_at' => '17:00', 'is_closed' => 0];
        $schedule[2] = ['opens_at' => '10:00', 'closes_at' => '09:00', 'is_closed' => 0];

        $this->actingAs($user)->withSession(['business_id' => $business->id])
            ->from(route('schedules.edit'))
            ->put(route('schedules.update'), ['schedule' => $schedule])
            ->assertSessionHasErrors('schedule.2.closes_at');

        $this->assertDatabaseHas('business_schedules', [
            'business_id' => $business->id, 'weekday' => 1, 'opens_at' => '08:00', 'closes_at' => '18:00',
        ]);
    }

    public function test_onboarding_schedule_accepts_mobile_time_values(): void
    {
        [$user, $business] = $this->tenantUser();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('onboarding.store', 'horarios'), [
                'opens_at' => '08:00:00',
                'closes_at' => '18:00:00',
                'weekdays' => [1, 2, 3, 4, 5],
            ])->assertRedirect(route('onboarding.show', ['step' => 'servicio']));

        $this->assertDatabaseHas('business_schedules', [
            'business_id' => $business->id,
            'weekday' => 1,
            'opens_at' => '08:00',
            'closes_at' => '18:00',
            'is_closed' => false,
        ]);
    }

    public function test_onboarding_schedule_validation_message_is_readable(): void
    {
        [$user, $business] = $this->tenantUser();

        $response = $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->from(route('onboarding.show', ['step' => 'horarios']))
            ->post(route('onboarding.store', 'horarios'), [
                'opens_at' => 'bad',
                'closes_at' => '18:00',
                'weekdays' => [1, 2, 3, 4, 5],
            ]);

        $response->assertRedirect(route('onboarding.show', ['step' => 'horarios']))
            ->assertSessionHasErrors('opens_at');

        $message = session('errors')->first('opens_at');

        $this->assertStringContainsString('hora de apertura', $message);
        $this->assertStringContainsString('08:00', $message);
        $this->assertStringNotContainsString('opens_at', $message);
        $this->assertStringNotContainsString('formato H:i', $message);
    }

    public function test_business_settings_profile_preferences_and_branches_can_be_updated(): void
    {
        [$user, $business] = $this->tenantUser();
        $branch = $business->branches()->firstOrFail();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->put(route('settings.business.update'), [
                'name' => 'TREBBIA Centro',
                'industry' => 'Salud',
                'email' => 'hola@trebbia.test',
                'phone' => '3001234567',
                'timezone' => 'America/Bogota',
                'currency' => 'USD',
            ])->assertRedirect(route('settings.index'));

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->put(route('settings.preferences.update'), [
                'slot_interval_minutes' => 15,
                'booking_notice_minutes' => 240,
                'allow_public_booking' => 1,
                'require_manual_confirmation' => 1,
                'notify_email' => 1,
                'notify_whatsapp' => 0,
            ])->assertRedirect(route('settings.index'));

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('settings.branches.store'), [
                'name' => 'Sede norte',
                'phone' => '3010000000',
                'address' => 'Calle 10',
                'is_main' => 1,
                'is_active' => 1,
            ])->assertRedirect(route('settings.index'));

        $this->assertDatabaseHas('businesses', [
            'id' => $business->id,
            'name' => 'TREBBIA Centro',
            'currency' => 'USD',
        ]);
        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'slot_interval_minutes' => 15,
            'booking_notice_minutes' => 240,
        ]);
        $this->assertDatabaseHas('branches', [
            'business_id' => $business->id,
            'name' => 'Sede norte',
            'is_main' => true,
        ]);
        $this->assertDatabaseHas('branches', [
            'id' => $branch->id,
            'is_main' => false,
        ]);
    }

    public function test_branch_can_be_archived_from_settings_without_losing_related_records(): void
    {
        [$user, $business] = $this->tenantUser();
        $branch = $business->branches()->create([
            'name' => 'Sede secundaria',
            'phone' => '3020000000',
            'address' => 'Calle 20',
            'is_main' => false,
            'is_active' => true,
        ]);
        $professional = $business->professionals()->create([
            'branch_id' => $branch->id,
            'name' => 'Dra. Sede',
            'is_active' => true,
        ]);
        $resource = $business->resources()->create([
            'branch_id' => $branch->id,
            'name' => 'Consultorio 2',
            'type' => 'Consultorio',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->delete(route('settings.branches.destroy', $branch))
            ->assertRedirect(route('settings.index'));

        $this->assertSoftDeleted('branches', ['id' => $branch->id]);
        $this->assertNull($professional->fresh()->branch_id);
        $this->assertNull($resource->fresh()->branch_id);
    }

    public function test_main_branch_cannot_be_archived_from_settings(): void
    {
        [$user, $business] = $this->tenantUser();
        $branch = $business->branches()->where('is_main', true)->firstOrFail();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->delete(route('settings.branches.destroy', $branch))
            ->assertSessionHasErrors('branch');

        $this->assertDatabaseHas('branches', [
            'id' => $branch->id,
            'deleted_at' => null,
        ]);
    }

    public function test_settings_page_shows_users_and_business_summary(): void
    {
        [$user, $business] = $this->tenantUser();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('settings.index'))
            ->assertOk()
            ->assertSee('data-settings-tab="profile"', false)
            ->assertSee('data-settings-tab="agenda"', false)
            ->assertSee('data-settings-tab="whatsapp"', false)
            ->assertSee('data-settings-panel="team"', false)
            ->assertSee('Perfil del negocio')
            ->assertSee('Preferencias de agenda')
            ->assertSee('Canal comercial WhatsApp')
            ->assertSee('Reservas por enlace y QR')
            ->assertSee('Canal WhatsApp')
            ->assertSee('Sedes')
            ->assertSee('Usuarios y roles')
            ->assertSee($user->email);
    }

    public function test_whatsapp_channel_settings_can_be_updated(): void
    {
        [$user, $business] = $this->tenantUser();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->put(route('settings.whatsapp.update'), [
                'enabled' => 1,
                'phone' => '+57 311 330 2090',
                'display_name' => 'TREBBIA Salud',
                'entry_message' => 'Hola, quiero agendar una cita',
                'welcome_message' => 'Bienvenido a TREBBIA Salud.',
                'unavailable_message' => 'No hay horarios para esa opcion.',
                'confirmation_message' => 'Tu cita quedo lista.',
                'appointment_status' => 'confirmed',
                'phone_number_id' => '1234567890',
                'waba_id' => '9876543210',
                'access_token' => 'EAAB_demo_token',
                'billing_owner_confirmed' => 1,
            ])
            ->assertRedirect(route('settings.index'));

        $business->refresh();
        $settings = $business->settings()->firstOrFail()->whatsapp_settings;

        $this->assertTrue($settings['enabled']);
        $this->assertSame('573113302090', $settings['phone']);
        $this->assertSame('confirmed', $settings['appointment_status']);
        $this->assertSame('configured', $settings['status']);
        $this->assertSame('cloud_api_manual', $settings['mode']);
        $this->assertSame('business_owned', $settings['billing_model']);
        $this->assertTrue($settings['billing_owner_confirmed']);
        $this->assertDatabaseHas('whatsapp_accounts', [
            'business_id' => $business->id,
            'phone_number_id' => '1234567890',
            'waba_id' => '9876543210',
            'is_active' => true,
        ]);
    }

    public function test_team_invitation_creates_pending_invitation_for_new_email(): void
    {
        [$user, $business] = $this->tenantUser();
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('team.invitations.store'), [
                'name' => 'Recepcion Demo',
                'email' => 'recepcion@example.com',
                'role' => BusinessUser::ROLE_RECEPTIONIST,
                'professional_id' => $professional->id,
            ])->assertRedirect(route('settings.index'));

        $this->assertDatabaseHas('business_invitations', [
            'business_id' => $business->id,
            'email' => 'recepcion@example.com',
            'role' => BusinessUser::ROLE_RECEPTIONIST,
            'status' => BusinessInvitation::STATUS_PENDING,
        ]);
    }

    public function test_existing_user_can_be_added_to_business_and_linked_to_professional(): void
    {
        [$user, $business] = $this->tenantUser();
        $existingUser = User::factory()->create(['email' => 'pro@example.com']);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('team.invitations.store'), [
                'email' => $existingUser->email,
                'role' => BusinessUser::ROLE_PROFESSIONAL,
                'professional_id' => $professional->id,
            ])->assertRedirect(route('settings.index'));

        $this->assertDatabaseHas('business_users', [
            'business_id' => $business->id,
            'user_id' => $existingUser->id,
            'role' => BusinessUser::ROLE_PROFESSIONAL,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('professionals', [
            'id' => $professional->id,
            'user_id' => $existingUser->id,
        ]);
    }

    public function test_team_member_role_and_status_can_be_updated(): void
    {
        [$user, $business] = $this->tenantUser();
        $memberUser = User::factory()->create(['email' => 'admin@example.com']);
        $member = BusinessUser::create([
            'business_id' => $business->id,
            'user_id' => $memberUser->id,
            'role' => BusinessUser::ROLE_RECEPTIONIST,
            'permissions' => BusinessUser::ROLE_PERMISSIONS[BusinessUser::ROLE_RECEPTIONIST],
            'is_active' => true,
            'joined_at' => now(),
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->patch(route('team.members.update', $member), [
                'role' => BusinessUser::ROLE_ADMIN,
                'is_active' => 0,
            ])->assertRedirect(route('settings.index'));

        $this->assertDatabaseHas('business_users', [
            'id' => $member->id,
            'role' => BusinessUser::ROLE_ADMIN,
            'is_active' => false,
        ]);
    }

    public function test_team_invitation_respects_user_limit(): void
    {
        [$user, $business] = $this->tenantUser();
        $plan = Plan::create([
            'name' => 'Limitado',
            'code' => 'limited',
            'monthly_price_cents' => 10000,
            'limits' => ['users' => 1],
            'entitlements' => ['team.manage' => true],
            'features' => [],
            'is_active' => true,
        ]);
        $business->subscription()->create([
            'plan_id' => $plan->id,
            'status' => 'active',
            'current_period_ends_at' => now()->addMonth(),
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->from(route('settings.index'))
            ->post(route('team.invitations.store'), [
                'email' => 'blocked@example.com',
                'role' => BusinessUser::ROLE_ADMIN,
            ])->assertRedirect(route('settings.index'))
            ->assertSessionHasErrors('email');

        $this->assertDatabaseMissing('business_invitations', [
            'business_id' => $business->id,
            'email' => 'blocked@example.com',
        ]);
    }

    public function test_appointment_respects_configured_slot_interval(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update(['slot_interval_minutes' => 30, 'booking_notice_minutes' => 0]);
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);
        $this->openWeekday($business, 1);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->from(route('agenda.create'))
            ->post(route('agenda.store'), [
                'service_id' => $service->id,
                'professional_id' => $professional->id,
                'date' => '2026-09-07',
                'starts_at' => '09:15',
                'status' => 'scheduled',
            ])->assertRedirect(route('agenda.create'))
            ->assertSessionHasErrors('starts_at');

        $this->assertSame(0, Appointment::where('business_id', $business->id)->count());
    }

    public function test_user_can_create_appointment_for_active_business(): void
    {
        [$user, $business] = $this->tenantUser();
        $client = $business->clients()->create(['name' => 'Ana Ruiz']);
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);
        $this->openWeekday($business, 1);
        $date = CarbonImmutable::now()->next('monday')->toDateString();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('agenda.store'), [
                'client_id' => $client->id,
                'service_id' => $service->id,
                'professional_id' => $professional->id,
                'date' => $date,
                'starts_at' => '09:00:00',
                'status' => 'scheduled',
            ])->assertRedirect(route('agenda.index', ['date' => $date]));

        $this->assertDatabaseHas('appointments', [
            'business_id' => $business->id,
            'client_id' => $client->id,
            'professional_id' => $professional->id,
            'service_id' => $service->id,
            'status' => 'scheduled',
            'source_channel' => Appointment::SOURCE_INTERNAL,
        ]);
    }

    public function test_confirmed_internal_appointment_notifies_client(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'notification_preferences' => [
                'email' => true,
                'whatsapp' => false,
            ],
        ]);
        $client = $business->clients()->create(['name' => 'Ana Confirmada', 'email' => 'ana.confirmada@example.com']);
        $service = $business->services()->create(['name' => 'Consulta confirmada', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);
        $this->openWeekday($business, 1);

        Mail::fake();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('agenda.store'), [
                'client_id' => $client->id,
                'service_id' => $service->id,
                'professional_id' => $professional->id,
                'date' => '2026-09-07',
                'starts_at' => '14:00',
                'status' => Appointment::STATUS_CONFIRMED,
            ])->assertRedirect(route('agenda.index', ['date' => '2026-09-07']));

        Mail::assertSent(AppointmentTransactionalNotification::class, function (AppointmentTransactionalNotification $mail): bool {
            return $mail->event === 'appointment_confirmed'
                && $mail->recipientType === 'client'
                && $mail->hasTo('ana.confirmada@example.com');
        });
    }

    public function test_cancelled_appointment_notifies_client(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'notification_preferences' => [
                'email' => true,
                'whatsapp' => false,
            ],
        ]);
        $client = $business->clients()->create(['name' => 'Ana Cancelada', 'email' => 'ana.cancelada@example.com']);
        $service = $business->services()->create(['name' => 'Consulta cancelada', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);
        $this->openWeekday($business, 1);
        $appointment = $business->appointments()->create([
            'client_id' => $client->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 15:00:00',
            'ends_at' => '2026-09-07 16:00:00',
            'status' => Appointment::STATUS_CONFIRMED,
        ]);

        Mail::fake();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->put(route('agenda.update', $appointment), [
                'client_id' => $client->id,
                'service_id' => $service->id,
                'professional_id' => $professional->id,
                'date' => '2026-09-07',
                'starts_at' => '15:00',
                'status' => Appointment::STATUS_CANCELLED,
            ])->assertRedirect(route('agenda.index', ['date' => '2026-09-07']));

        Mail::assertSent(AppointmentTransactionalNotification::class, function (AppointmentTransactionalNotification $mail): bool {
            return $mail->event === 'appointment_cancelled'
                && $mail->recipientType === 'client'
                && $mail->hasTo('ana.cancelada@example.com');
        });
    }

    public function test_updated_appointment_schedule_notifies_client(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'notification_preferences' => [
                'email' => true,
                'whatsapp' => false,
            ],
        ]);
        $client = $business->clients()->create(['name' => 'Ana Editada', 'email' => 'ana.editada@example.com']);
        $service = $business->services()->create(['name' => 'Consulta editada', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);
        $this->openWeekday($business, 1);
        $appointment = $business->appointments()->create([
            'client_id' => $client->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 14:00:00',
            'ends_at' => '2026-09-07 15:00:00',
            'status' => Appointment::STATUS_CONFIRMED,
        ]);

        Mail::fake();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->put(route('agenda.update', $appointment), [
                'client_id' => $client->id,
                'service_id' => $service->id,
                'professional_id' => $professional->id,
                'date' => '2026-09-07',
                'starts_at' => '15:00',
                'status' => Appointment::STATUS_CONFIRMED,
            ])->assertRedirect(route('agenda.index', ['date' => '2026-09-07']));

        Mail::assertSent(AppointmentTransactionalNotification::class, function (AppointmentTransactionalNotification $mail): bool {
            return $mail->event === 'appointment_rescheduled'
                && $mail->recipientType === 'client'
                && $mail->hasTo('ana.editada@example.com')
                && $mail->previousSchedule !== null;
        });
    }

    public function test_blocked_time_preview_shows_affected_appointments_before_saving(): void
    {
        [$user, $business] = $this->tenantUser();
        $client = $business->clients()->create(['name' => 'Maria Impacto']);
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);
        $this->openWeekday($business, 1);

        $business->appointments()->create([
            'client_id' => $client->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 09:00:00',
            'ends_at' => '2026-09-07 10:00:00',
            'status' => Appointment::STATUS_SCHEDULED,
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('blocked-times.create', [
                'preview' => 1,
                'scope' => 'professional',
                'professional_id' => $professional->id,
                'mode' => 'single',
                'date' => '2026-09-07',
                'starts_at' => '08:00',
                'ends_at' => '12:00',
                'reason' => 'Enfermedad',
            ]))
            ->assertOk()
            ->assertSee('Impacto detectado')
            ->assertSee('1 cita afectada')
            ->assertSee('Maria Impacto');

        $this->assertDatabaseCount('blocked_times', 0);
    }

    public function test_blocked_time_can_be_saved_after_impact_confirmation_and_appears_in_agenda(): void
    {
        [$user, $business] = $this->tenantUser();
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('blocked-times.store'), [
                'scope' => 'professional',
                'professional_id' => $professional->id,
                'mode' => 'single',
                'date' => now($business->timezone)->addDay()->toDateString(),
                'starts_at' => '13:00:00',
                'ends_at' => '15:00:00',
                'reason' => 'Incapacidad',
                'confirm_impact' => 1,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('blocked_times', [
            'business_id' => $business->id,
            'professional_id' => $professional->id,
            'reason' => 'Incapacidad',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('agenda.index'))
            ->assertOk()
            ->assertSee('Bloqueos proximos')
            ->assertSee('Incapacidad');
    }

    public function test_blocked_time_can_be_created_for_multiple_weekdays(): void
    {
        [$user, $business] = $this->tenantUser();
        $professional = $business->professionals()->create(['name' => 'Dra. Bloques', 'is_active' => true]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('blocked-times.create', [
                'preview' => 1,
                'mode' => 'multiple',
                'scope' => 'professional',
                'professional_id' => $professional->id,
                'date_from' => '2026-09-07',
                'date_to' => '2026-09-11',
                'weekdays' => [1, 2, 3, 4, 5],
                'starts_at' => '15:00',
                'ends_at' => '16:00',
                'reason' => 'Bloqueo personal',
            ]))
            ->assertOk()
            ->assertSee('Impacto detectado');

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('blocked-times.store'), [
                'mode' => 'multiple',
                'scope' => 'professional',
                'professional_id' => $professional->id,
                'date_from' => '2026-09-07',
                'date_to' => '2026-09-11',
                'weekdays' => [1, 2, 3, 4, 5],
                'starts_at' => '15:00',
                'ends_at' => '16:00',
                'reason' => 'Bloqueo personal',
                'confirm_impact' => 1,
            ])
            ->assertRedirect();

        $this->assertSame(5, $business->blockedTimes()->count());
        $this->assertDatabaseHas('blocked_times', [
            'business_id' => $business->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 15:00:00',
            'ends_at' => '2026-09-07 16:00:00',
            'reason' => 'Bloqueo personal',
        ]);
        $this->assertDatabaseHas('blocked_times', [
            'business_id' => $business->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-11 15:00:00',
            'ends_at' => '2026-09-11 16:00:00',
        ]);
    }

    public function test_blocked_time_resolution_suggests_and_reschedules_affected_appointment(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'notification_preferences' => [
                'email' => true,
                'whatsapp' => false,
            ],
        ]);
        $client = $business->clients()->create(['name' => 'Ana Reprogramar', 'email' => 'ana.reprogramar@example.com', 'phone' => '573001112233']);
        $service = $business->services()->create(['name' => 'Fisioterapia', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Laura Mora', 'is_active' => true]);
        $this->openWeekday($business, 1);

        $appointment = $business->appointments()->create([
            'client_id' => $client->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 09:00:00',
            'ends_at' => '2026-09-07 10:00:00',
            'status' => Appointment::STATUS_CONFIRMED,
        ]);

        $blockedTime = $business->blockedTimes()->create([
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 08:00:00',
            'ends_at' => '2026-09-07 10:00:00',
            'reason' => 'Emergencia',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('blocked-times.show', $blockedTime))
            ->assertOk()
            ->assertSee('Reprogramacion asistida')
            ->assertSee('Ana Reprogramar')
            ->assertSee('10:00')
            ->assertSee('Mensaje sugerido');

        Mail::fake();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->patch(route('agenda.reschedule', $appointment), [
                'date' => '2026-09-07',
                'starts_at' => '10:00:00',
                'return_to' => route('blocked-times.show', $blockedTime),
            ])
            ->assertRedirect(route('blocked-times.show', $blockedTime));

        Mail::assertSent(AppointmentTransactionalNotification::class, function (AppointmentTransactionalNotification $mail): bool {
            return $mail->event === 'appointment_rescheduled'
                && $mail->recipientType === 'client'
                && $mail->hasTo('ana.reprogramar@example.com')
                && $mail->previousSchedule !== null;
        });

        $appointment->refresh();

        $this->assertSame('2026-09-07 10:00:00', $appointment->starts_at->format('Y-m-d H:i:s'));
        $this->assertTrue($appointment->source_metadata['reschedule_contact_pending']);
    }

    public function test_rescheduled_appointment_contact_status_can_be_tracked(): void
    {
        [$user, $business] = $this->tenantUser();
        $client = $business->clients()->create(['name' => 'Laura Contacto', 'phone' => '573001112233']);
        $service = $business->services()->create(['name' => 'Fisioterapia', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Seguimiento', 'is_active' => true]);

        $appointment = $business->appointments()->create([
            'client_id' => $client->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => now($business->timezone)->addDay()->setTime(10, 0),
            'ends_at' => now($business->timezone)->addDay()->setTime(11, 0),
            'status' => Appointment::STATUS_CONFIRMED,
            'source_metadata' => [
                'reschedule_contact_pending' => true,
                'reschedule_contact_status' => Appointment::CONTACT_PENDING,
            ],
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->patch(route('agenda.contact-status', $appointment), [
                'contact_status' => Appointment::CONTACT_SENT,
                'return_to' => route('agenda.index'),
            ])
            ->assertRedirect(route('agenda.index'));

        $appointment->refresh();

        $this->assertSame(Appointment::CONTACT_SENT, $appointment->source_metadata['reschedule_contact_status']);
        $this->assertTrue($appointment->source_metadata['reschedule_contact_pending']);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('agenda.index'))
            ->assertOk()
            ->assertSee('Seguimiento de contacto')
            ->assertSee('Mensaje enviado');

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('pendiente por contacto')
            ->assertSee('Mensaje enviado');

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->patch(route('agenda.contact-status', $appointment), [
                'contact_status' => Appointment::CONTACT_CONFIRMED,
            ])
            ->assertRedirect(route('agenda.index'));

        $appointment->refresh();

        $this->assertSame(Appointment::CONTACT_CONFIRMED, $appointment->source_metadata['reschedule_contact_status']);
        $this->assertFalse($appointment->source_metadata['reschedule_contact_pending']);
    }

    public function test_whatsapp_contact_center_groups_manual_follow_up_work(): void
    {
        [$user, $business] = $this->tenantUser();
        $settings = $business->settings()->firstOrCreate([]);
        $settings->update([
            'whatsapp_settings' => [
                'enabled' => true,
                'phone' => '573113302090',
                'entry_message' => 'Hola, quiero agendar una cita',
            ],
            'public_booking_settings' => [
                'allow_public_booking' => true,
            ],
        ]);
        $client = $business->clients()->create(['name' => 'Cliente WhatsApp', 'phone' => '573001112233']);
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Contacto', 'is_active' => true]);
        $appointment = $business->appointments()->create([
            'client_id' => $client->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => now($business->timezone)->addDay()->setTime(9, 0),
            'ends_at' => now($business->timezone)->addDay()->setTime(10, 0),
            'status' => Appointment::STATUS_CONFIRMED,
            'source_metadata' => [
                'reschedule_contact_pending' => true,
                'reschedule_contact_status' => Appointment::CONTACT_CALL_REQUIRED,
            ],
        ]);
        $business->bookingRequests()->create([
            'client_id' => $client->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => now($business->timezone)->addDays(2)->setTime(11, 0),
            'ends_at' => now($business->timezone)->addDays(2)->setTime(12, 0),
            'status' => BookingRequest::STATUS_PENDING,
            'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
            'requested_at' => now(),
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('whatsapp-contact.index'))
            ->assertOk()
            ->assertSee('Contacto WhatsApp')
            ->assertSee('Todo lo que debes gestionar por WhatsApp')
            ->assertSee('Cliente WhatsApp')
            ->assertSee('Requiere llamada')
            ->assertSee('Solicitudes pendientes')
            ->assertSee('Abrir WhatsApp');

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->patch(route('agenda.contact-status', $appointment), [
                'contact_status' => Appointment::CONTACT_CONFIRMED,
                'return_to' => route('whatsapp-contact.index'),
            ])
            ->assertRedirect(route('whatsapp-contact.index'));

        $appointment->refresh();

        $this->assertFalse($appointment->source_metadata['reschedule_contact_pending']);
    }

    public function test_blocked_time_rejects_professional_from_another_business(): void
    {
        [$user, $business] = $this->tenantUser();
        [, $otherBusiness] = $this->tenantUser('Otra Clinica', 'other-owner@example.com');
        $otherProfessional = $otherBusiness->professionals()->create(['name' => 'Profesional externo', 'is_active' => true]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->from(route('blocked-times.create'))
            ->post(route('blocked-times.store'), [
                'scope' => 'professional',
                'professional_id' => $otherProfessional->id,
                'date' => '2026-09-07',
                'starts_at' => '13:00',
                'ends_at' => '15:00',
                'reason' => 'Otro',
                'confirm_impact' => 1,
            ])
            ->assertRedirect(route('blocked-times.create'))
            ->assertSessionHasErrors('professional_id');

        $this->assertDatabaseCount('blocked_times', 0);
    }

    public function test_appointment_cannot_overlap_same_professional(): void
    {
        [$user, $business] = $this->tenantUser();
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);
        $this->openWeekday($business, 1);

        $business->appointments()->create([
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 09:00:00',
            'ends_at' => '2026-09-07 10:00:00',
            'status' => 'scheduled',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->from(route('agenda.create'))
            ->post(route('agenda.store'), [
                'service_id' => $service->id,
                'professional_id' => $professional->id,
                'date' => '2026-09-07',
                'starts_at' => '09:30',
                'status' => 'scheduled',
            ])->assertRedirect(route('agenda.create'))
            ->assertSessionHasErrors('starts_at');

        $this->assertSame(1, Appointment::where('business_id', $business->id)->count());
    }

    public function test_professional_services_and_schedule_can_be_configured(): void
    {
        [$user, $business] = $this->tenantUser();
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('profesionales.store'), [
                'name' => 'Dra. Mora',
                'title' => 'Fisioterapeuta',
                'is_active' => 1,
                'service_ids' => [$service->id],
                'schedule' => [
                    1 => ['starts_at' => '09:00:00', 'ends_at' => '17:00:00', 'is_closed' => 0],
                    2 => ['starts_at' => '09:00', 'ends_at' => '17:00', 'is_closed' => 0],
                    3 => ['starts_at' => '09:00', 'ends_at' => '17:00', 'is_closed' => 0],
                    4 => ['starts_at' => '09:00', 'ends_at' => '17:00', 'is_closed' => 0],
                    5 => ['starts_at' => '09:00', 'ends_at' => '17:00', 'is_closed' => 0],
                    6 => ['starts_at' => '09:00', 'ends_at' => '12:00', 'is_closed' => 1],
                    7 => ['starts_at' => '09:00', 'ends_at' => '12:00', 'is_closed' => 1],
                ],
            ])->assertRedirect(route('profesionales.index'));

        $professional = Professional::where('business_id', $business->id)->where('name', 'Dra. Mora')->firstOrFail();

        $this->assertDatabaseHas('professional_service', [
            'business_id' => $business->id,
            'professional_id' => $professional->id,
            'service_id' => $service->id,
        ]);
        $this->assertDatabaseHas('professional_schedules', [
            'business_id' => $business->id,
            'professional_id' => $professional->id,
            'weekday' => 1,
            'starts_at' => '09:00',
            'ends_at' => '17:00',
            'is_closed' => false,
        ]);
    }

    public function test_appointment_requires_professional_service_match_when_service_has_assignments(): void
    {
        [$user, $business] = $this->tenantUser();
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);
        $otherProfessional = $business->professionals()->create(['name' => 'Carlos Rios', 'is_active' => true]);
        $service->professionals()->syncWithPivotValues([$professional->id], ['business_id' => $business->id]);
        $this->openWeekday($business, 1);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->from(route('agenda.create'))
            ->post(route('agenda.store'), [
                'service_id' => $service->id,
                'professional_id' => $otherProfessional->id,
                'date' => '2026-09-07',
                'starts_at' => '09:00',
                'status' => 'scheduled',
            ])->assertRedirect(route('agenda.create'))
            ->assertSessionHasErrors('starts_at');

        $this->assertSame(0, Appointment::where('business_id', $business->id)->count());
    }

    public function test_appointment_respects_professional_schedule(): void
    {
        [$user, $business] = $this->tenantUser();
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);
        $service->professionals()->syncWithPivotValues([$professional->id], ['business_id' => $business->id]);
        $this->openWeekday($business, 1);
        ProfessionalSchedule::create([
            'business_id' => $business->id,
            'professional_id' => $professional->id,
            'weekday' => 1,
            'starts_at' => '10:00',
            'ends_at' => '12:00',
            'is_closed' => false,
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->from(route('agenda.create'))
            ->post(route('agenda.store'), [
                'service_id' => $service->id,
                'professional_id' => $professional->id,
                'date' => '2026-09-07',
                'starts_at' => '09:00',
                'status' => 'scheduled',
            ])->assertRedirect(route('agenda.create'))
            ->assertSessionHasErrors('starts_at');

        $this->assertSame(0, Appointment::where('business_id', $business->id)->count());
    }

    public function test_user_cannot_edit_appointment_from_another_business(): void
    {
        [$user, $business] = $this->tenantUser();
        [, $otherBusiness] = $this->tenantUser('Other Agenda', 'agenda-owner@example.com');
        $appointment = $otherBusiness->appointments()->create([
            'starts_at' => '2026-09-07 09:00:00',
            'ends_at' => '2026-09-07 10:00:00',
            'status' => 'scheduled',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('agenda.edit', $appointment))
            ->assertNotFound();
    }

    public function test_agenda_supports_week_view_and_filters(): void
    {
        [$user, $business] = $this->tenantUser();
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $otherService = $business->services()->create(['name' => 'Masaje', 'duration_minutes' => 30, 'price_cents' => 50000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);
        $otherProfessional = $business->professionals()->create(['name' => 'Carlos Rios', 'is_active' => true]);

        $business->appointments()->create([
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 09:00:00',
            'ends_at' => '2026-09-07 10:00:00',
            'status' => 'confirmed',
        ]);
        $business->appointments()->create([
            'service_id' => $otherService->id,
            'professional_id' => $otherProfessional->id,
            'starts_at' => '2026-09-08 15:00:00',
            'ends_at' => '2026-09-08 15:30:00',
            'status' => 'scheduled',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('agenda.index', [
                'view' => 'week',
                'date' => '2026-09-07',
                'professional_id' => $professional->id,
                'service_id' => $service->id,
                'status' => 'confirmed',
            ]))
            ->assertOk()
            ->assertSee('Semana del 07/09/2026')
            ->assertSee('Consulta')
            ->assertSee('Dra. Mora')
            ->assertDontSee('15:00 - 15:30');
    }

    public function test_appointment_form_previews_availability_conflict(): void
    {
        [$user, $business] = $this->tenantUser();
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);
        $this->openWeekday($business, 1);

        $business->appointments()->create([
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 09:00:00',
            'ends_at' => '2026-09-07 10:00:00',
            'status' => 'scheduled',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('agenda.create', [
                'date' => '2026-09-07',
                'starts_at' => '09:30',
                'service_id' => $service->id,
                'professional_id' => $professional->id,
            ]))
            ->assertOk()
            ->assertSee('Disponibilidad por revisar')
            ->assertSee('El profesional ya tiene una cita en ese horario.');
    }

    public function test_automations_dashboard_creates_default_template(): void
    {
        [$user, $business] = $this->tenantUser();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('automations.index'))
            ->assertOk()
            ->assertSee('Automatizaciones')
            ->assertSee('Recordatorio de cita');

        $this->assertDatabaseHas('notification_templates', [
            'business_id' => $business->id,
            'name' => 'Recordatorio de cita',
            'trigger' => 'appointment_reminder',
        ]);
    }

    public function test_automation_template_can_be_toggled_from_dashboard(): void
    {
        [$user, $business] = $this->tenantUser();
        $template = $business->notificationTemplates()->create([
            'name' => 'Recordatorio WhatsApp',
            'channel' => 'whatsapp',
            'trigger' => 'appointment_reminder',
            'subject' => 'Recordatorio',
            'body' => 'Hola {cliente}, recuerda tu cita.',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->put(route('automations.templates.update', $template), [
                'name' => $template->name,
                'channel' => $template->channel,
                'trigger' => $template->trigger,
                'subject' => $template->subject,
                'body' => $template->body,
                'is_active' => 0,
            ])->assertRedirect(route('automations.index'));

        $this->assertFalse($template->fresh()->is_active);
    }

    public function test_reminder_can_be_scheduled_and_marked_sent(): void
    {
        [$user, $business] = $this->tenantUser();
        $client = $business->clients()->create(['name' => 'Ana Ruiz']);
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);
        $appointment = $business->appointments()->create([
            'client_id' => $client->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => now()->addDays(2)->setTime(9, 0),
            'ends_at' => now()->addDays(2)->setTime(10, 0),
            'status' => 'confirmed',
        ]);
        $template = $business->notificationTemplates()->create([
            'name' => 'WhatsApp 24 horas',
            'channel' => 'whatsapp',
            'trigger' => 'appointment_reminder',
            'body' => 'Hola {cliente}, tu cita de {servicio} es el {fecha} a las {hora}.',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('automations.reminders.schedule', $appointment), [
                'notification_template_id' => $template->id,
                'channel' => 'whatsapp',
                'scheduled_for' => now()->addDay()->setTime(9, 0)->format('Y-m-d H:i:s'),
            ])->assertRedirect(route('automations.index'));

        $reminder = AppointmentReminder::where('business_id', $business->id)->firstOrFail();
        $this->assertSame(AppointmentReminder::STATUS_PENDING, $reminder->status);
        $this->assertStringContainsString('Ana Ruiz', $reminder->message_snapshot);
        $this->assertStringContainsString('Consulta', $reminder->message_snapshot);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->patch(route('automations.reminders.sent', $reminder))
            ->assertRedirect(route('automations.index'));

        $this->assertDatabaseHas('appointment_reminders', [
            'id' => $reminder->id,
            'status' => AppointmentReminder::STATUS_SENT,
        ]);
        $this->assertNotNull($reminder->fresh()->sent_at);
    }

    public function test_user_cannot_schedule_reminder_for_other_business_appointment(): void
    {
        [$user, $business] = $this->tenantUser();
        [, $otherBusiness] = $this->tenantUser('Other Automation', 'automation-owner@example.com');
        $appointment = $otherBusiness->appointments()->create([
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
            'status' => 'scheduled',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('automations.reminders.schedule', $appointment), [
                'channel' => 'manual',
                'scheduled_for' => now()->format('Y-m-d H:i:s'),
            ])->assertNotFound();
    }

    public function test_reports_show_operational_metrics_for_selected_range(): void
    {
        [$user, $business] = $this->tenantUser();
        $client = $business->clients()->create(['name' => 'Ana Ruiz']);
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 12000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);

        $business->appointments()->create([
            'client_id' => $client->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-10 09:00:00',
            'ends_at' => '2026-09-10 10:00:00',
            'status' => 'completed',
        ]);
        $business->appointments()->create([
            'client_id' => $client->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-11 09:00:00',
            'ends_at' => '2026-09-11 10:00:00',
            'status' => 'cancelled',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('reports.index', [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
            ]))
            ->assertOk()
            ->assertSee('Reportes')
            ->assertSee('Ingresos estimados')
            ->assertSee('$120.000')
            ->assertSee('Consulta')
            ->assertSee('Dra. Mora')
            ->assertSee('Completadas')
            ->assertSee('Canceladas');
    }

    public function test_reports_only_include_active_business_data(): void
    {
        [$user, $business] = $this->tenantUser();
        [, $otherBusiness] = $this->tenantUser('Other Reports', 'reports-owner@example.com');
        $service = $business->services()->create(['name' => 'Consulta propia', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Propia', 'is_active' => true]);
        $otherService = $otherBusiness->services()->create(['name' => 'Servicio ajeno', 'duration_minutes' => 60, 'price_cents' => 90000, 'is_active' => true]);
        $otherProfessional = $otherBusiness->professionals()->create(['name' => 'Dr. Ajeno', 'is_active' => true]);

        $business->appointments()->create([
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-10 09:00:00',
            'ends_at' => '2026-09-10 10:00:00',
            'status' => 'completed',
        ]);
        $otherBusiness->appointments()->create([
            'service_id' => $otherService->id,
            'professional_id' => $otherProfessional->id,
            'starts_at' => '2026-09-10 09:00:00',
            'ends_at' => '2026-09-10 10:00:00',
            'status' => 'completed',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('reports.index', [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
            ]))
            ->assertOk()
            ->assertSee('Consulta propia')
            ->assertSee('Dra. Propia')
            ->assertDontSee('Servicio ajeno')
            ->assertDontSee('Dr. Ajeno');
    }

    public function test_membership_dashboard_creates_plans_and_shows_usage(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'price_cents' => 80000, 'is_active' => true]);
        $business->professionals()->create(['name' => 'Dra. Mora', 'is_active' => true]);
        $business->appointments()->create([
            'starts_at' => now()->startOfMonth()->addDay()->setTime(9, 0),
            'ends_at' => now()->startOfMonth()->addDay()->setTime(10, 0),
            'status' => 'scheduled',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('membership.index'))
            ->assertOk()
            ->assertSee('Membresia')
            ->assertSee('Prueba gratuita')
            ->assertSee('TREBBIA Esencial')
            ->assertSee('TREBBIA Profesional')
            ->assertSee('Citas mensuales')
            ->assertSee('Uso: 1 de 120');

        $this->assertDatabaseHas('plans', ['code' => 'essential']);
        $this->assertDatabaseHas('subscriptions', [
            'business_id' => $business->id,
            'status' => 'trialing',
        ]);
    }

    public function test_membership_plan_can_be_requested_without_granting_free_active_access(): void
    {
        [$user, $business] = $this->tenantUser();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('membership.index'))
            ->assertOk();

        $plan = Plan::where('code', 'professional')->firstOrFail();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->put(route('membership.update'), [
                'plan_id' => $plan->id,
            ])->assertRedirect(route('membership.index'));

        $this->assertDatabaseHas('subscriptions', [
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'trialing',
        ]);
        $this->assertDatabaseHas('subscription_events', [
            'business_id' => $business->id,
            'to_plan_id' => $plan->id,
            'reason' => 'plan_requested',
        ]);
    }

    public function test_superadmin_can_access_platform_admin_without_business(): void
    {
        $superadmin = User::factory()->create([
            'email' => 'admin@trebbia.app',
            'platform_role' => 'superadmin',
            'platform_permissions' => ['*'],
            'platform_access_enabled_at' => now(),
        ]);

        $this->actingAs($superadmin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Panel de plataforma');
    }

    public function test_business_user_cannot_access_platform_admin(): void
    {
        [$user] = $this->tenantUser();

        $this->actingAs($user)
            ->get(route('admin.dashboard'))
            ->assertForbidden();
    }

    public function test_superadmin_can_invite_a_customer_and_the_trial_starts_when_the_customer_creates_a_business(): void
    {
        $superadmin = User::factory()->create([
            'platform_role' => 'superadmin', 'platform_access_enabled_at' => now(), 'platform_permissions' => ['*'],
        ]);
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.transport' => 'array']);
        $data = ['name' => 'Cliente invitado', 'email' => 'invitado@example.com'];
        $this->actingAs(User::factory()->create())->post(route('admin.users.store'), $data)->assertForbidden();
        $this->actingAs($superadmin)->post(route('admin.users.store'), $data)
            ->assertRedirect(route('admin.users.index', ['q' => $data['email']]))->assertSessionHasNoErrors();
        $customer = User::where('email', $data['email'])->sole();
        $this->assertNotNull($customer->assisted_invite_key);
        $this->assertFalse($customer->isPlatformAdmin());
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseHas('platform_audit_logs', ['user_id' => $superadmin->id, 'action' => 'assisted_user_created', 'auditable_id' => $customer->id]);
        $oldLink = URL::temporarySignedRoute('assisted-invitation.show', now()->addDays(7), ['key' => $customer->assisted_invite_key]);
        $this->post(route('admin.users.invitation', $customer))->assertRedirect();
        $link = URL::temporarySignedRoute('assisted-invitation.show', now()->addDays(7), ['key' => $customer->fresh()->assisted_invite_key]);
        $this->post(route('logout'))->assertRedirect();
        $this->get($oldLink)->assertNotFound();
        $this->get($link.'&changed=1')->assertForbidden();
        $this->get($link)->assertOk()->assertSee('Activa tu cuenta');
        $password = ['password' => 'Prueba-segura-2026', 'password_confirmation' => 'Prueba-segura-2026'];
        $this->from($link)->post($link, $password)->assertSessionHasErrors('accept_trial');
        $this->post($link, $password + ['accept_trial' => 1])->assertRedirect(route('business.create'));
        $this->assertAuthenticatedAs($customer);
        $this->assertNull($customer->fresh()->assisted_invite_key);
        $this->assertDatabaseCount('subscriptions', 0);

        $this->post(route('business.store'), [
            'name' => 'Negocio invitado', 'industry' => 'Fisioterapia', 'timezone' => 'America/Bogota',
        ])->assertRedirect();
        $business = $customer->ownedBusinesses()->sole();
        $this->assertDatabaseHas('subscriptions', ['business_id' => $business->id, 'status' => 'trialing', 'plan_id' => null]);
        $this->post(route('logout'));
        $this->get($link)->assertNotFound();
    }

    public function test_superadmin_can_update_subscription_and_audit_is_recorded(): void
    {
        [, $business] = $this->tenantUser();
        $superadmin = User::factory()->create([
            'email' => 'admin@trebbia.app',
            'platform_role' => 'superadmin',
            'platform_permissions' => ['*'],
            'platform_access_enabled_at' => now(),
        ]);

        $this->actingAs($superadmin)->get(route('admin.subscriptions.index'))->assertOk();

        $plan = Plan::where('code', 'professional')->firstOrFail();
        $subscription = $business->subscription()->firstOrFail();

        $this->actingAs($superadmin)
            ->patch(route('admin.subscriptions.update', $subscription), [
                'status' => Subscription::STATUS_ACTIVE,
                'plan_id' => $plan->id,
                'reason' => 'Pago confirmado manualmente',
            ])
            ->assertRedirect(route('admin.subscriptions.index'));

        $this->assertDatabaseHas('subscriptions', [
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => Subscription::STATUS_ACTIVE,
        ]);
        $this->assertDatabaseHas('platform_audit_logs', [
            'user_id' => $superadmin->id,
            'business_id' => $business->id,
            'action' => 'subscription.updated',
            'reason' => 'Pago confirmado manualmente',
        ]);

        $subscription->update(['current_period_ends_at' => now()->addDays(5)]);
        $periodEnd = $subscription->fresh()->current_period_ends_at;
        $index = route('admin.subscriptions.index', ['q' => $business->owner->email, 'status' => 'due_soon', 'sort' => 'due']);
        $this->get($index.'&manage='.$subscription->id)
            ->assertOk()
            ->assertSee($business->name)
            ->assertSee('Guardar cambios')
            ->assertSee('Confirmar renovación');

        $payload = [
            'status' => Subscription::STATUS_ACTIVE,
            'reason' => 'Revision de periodo',
            'redirect_to' => $index,
        ];
        $this->patch(route('admin.subscriptions.update', $subscription), $payload + ['operation' => 'edit'])
            ->assertRedirect($index);
        $this->assertTrue($periodEnd->equalTo($subscription->fresh()->current_period_ends_at));

        $this->patch(route('admin.subscriptions.update', $subscription), $payload + ['operation' => 'renew'])
            ->assertRedirect($index);
        $this->assertSame(now()->addMonthNoOverflow()->toDateString(), $subscription->fresh()->current_period_ends_at->toDateString());
    }

    public function test_superadmin_can_register_manual_payment_and_activate_subscription(): void
    {
        [, $business] = $this->tenantUser();
        $superadmin = User::factory()->create([
            'email' => 'payments@trebbia.app',
            'platform_role' => 'superadmin',
            'platform_permissions' => ['*'],
            'platform_access_enabled_at' => now(),
        ]);
        $plan = Plan::where('code', 'professional')->firstOrFail();
        $subscription = $business->subscription()->firstOrFail();

        $this->actingAs($superadmin)
            ->get(route('admin.payments.index'))
            ->assertOk()
            ->assertSee('Pagos manuales');

        $this->actingAs($superadmin)
            ->post(route('admin.payments.store'), [
                'business_id' => $business->id,
                'plan_id' => $plan->id,
                'amount' => 99000,
                'currency' => 'COP',
                'period_months' => 1,
                'payment_method' => 'bank_transfer',
                'reference' => 'TRX-1001',
                'paid_at' => now()->format('Y-m-d H:i:s'),
                'notes' => 'Pago confirmado por transferencia',
            ])
            ->assertRedirect(route('admin.payments.index'));

        $this->assertDatabaseHas('manual_payments', [
            'business_id' => $business->id,
            'subscription_id' => $subscription->id,
            'plan_id' => $plan->id,
            'recorded_by' => $superadmin->id,
            'amount_cents' => 9900000,
            'status' => ManualPayment::STATUS_CONFIRMED,
            'reference' => 'TRX-1001',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => Subscription::STATUS_ACTIVE,
        ]);
        $this->assertDatabaseHas('platform_audit_logs', [
            'user_id' => $superadmin->id,
            'business_id' => $business->id,
            'action' => 'manual_payment.confirmed',
            'reason' => 'Pago confirmado por transferencia',
        ]);
    }

    public function test_superadmin_can_view_business_admin_ficha_without_sensitive_records(): void
    {
        [, $business] = $this->tenantUser();
        $business->update([
            'industry' => 'Fisioterapia',
            'email' => 'agenda@clinica.test',
            'phone' => '3113302090',
        ]);
        $client = $business->clients()->create([
            'name' => 'Paciente Reservado',
            'email' => 'paciente@example.com',
            'phone' => '3001112233',
            'notes' => 'Nota privada del paciente',
            'is_active' => true,
        ]);
        $client->clinicalRecords()->create([
            'business_id' => $business->id,
            'record_date' => now()->toDateString(),
            'reason_for_visit' => 'Dolor reservado',
            'diagnosis' => 'Diagnostico sensible interno',
            'status' => ClinicalRecord::STATUS_DRAFT,
        ]);
        $plan = Plan::where('code', 'professional')->firstOrFail();
        $subscription = $business->subscription()->firstOrFail();
        $business->manualPayments()->create([
            'subscription_id' => $subscription->id,
            'plan_id' => $plan->id,
            'recorded_by' => $business->owner_id,
            'status' => ManualPayment::STATUS_CONFIRMED,
            'currency' => 'COP',
            'amount_cents' => 9900000,
            'period_months' => 1,
            'payment_method' => 'bank_transfer',
            'paid_at' => now(),
        ]);

        $superadmin = User::factory()->create([
            'email' => 'admin@trebbia.app',
            'platform_role' => 'superadmin',
            'platform_permissions' => ['*'],
            'platform_access_enabled_at' => now(),
        ]);

        $this->actingAs($superadmin)
            ->get(route('admin.businesses.show', $business))
            ->assertOk()
            ->assertSee('Ficha del business')
            ->assertSee('Clinica Demo')
            ->assertSee('agenda@clinica.test')
            ->assertSee('Pagos recientes')
            ->assertSee('Politica de soporte sensible')
            ->assertDontSee('Diagnostico sensible interno')
            ->assertDontSee('Nota privada del paciente');
    }

    public function test_superadmin_subscription_quick_action_returns_to_business_ficha(): void
    {
        [, $business] = $this->tenantUser();
        $superadmin = User::factory()->create([
            'email' => 'admin-return@trebbia.app',
            'platform_role' => 'superadmin',
            'platform_permissions' => ['*'],
            'platform_access_enabled_at' => now(),
        ]);
        $plan = Plan::where('code', 'professional')->firstOrFail();
        $subscription = $business->subscription()->firstOrFail();
        $returnUrl = route('admin.businesses.show', $business);

        $this->actingAs($superadmin)
            ->patch(route('admin.subscriptions.update', $subscription), [
                'status' => Subscription::STATUS_ACTIVE,
                'plan_id' => $plan->id,
                'reason' => 'Activacion desde ficha',
                'redirect_to' => $returnUrl,
            ])
            ->assertRedirect($returnUrl);
    }

    public function test_public_booking_page_requires_enabled_public_booking(): void
    {
        [, $business] = $this->tenantUser();
        $business->update(['status' => 'active']);
        $business->settings()->firstOrCreate([])->update([
            'public_booking_settings' => ['allow_public_booking' => false],
        ]);

        $this->get(route('public-booking.show', $business->slug))
            ->assertNotFound();
    }

    public function test_public_booking_link_opens_when_enabled_during_onboarding_trial(): void
    {
        [$user, $business] = $this->tenantUser();
        $this->assertSame('onboarding', $business->status);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->put(route('settings.preferences.update'), [
                'slot_interval_minutes' => 30,
                'booking_notice_minutes' => 120,
                'allow_public_booking' => 1,
                'require_manual_confirmation' => 1,
                'notify_email' => 0,
                'notify_whatsapp' => 0,
            ])->assertRedirect(route('settings.index'));

        $this->get(route('public-booking.show', $business->slug))
            ->assertOk()
            ->assertSee('Selecciona tu cita');
    }

    public function test_public_booking_page_shows_whatsapp_entry_point_when_enabled(): void
    {
        [, $business] = $this->tenantUser();
        $business->update(['status' => 'active']);
        $business->settings()->firstOrCreate([])->update([
            'public_booking_settings' => ['allow_public_booking' => true],
            'whatsapp_settings' => [
                'enabled' => true,
                'phone' => '573113302090',
                'entry_message' => 'Hola, quiero agendar una cita',
            ],
        ]);

        $this->get(route('public-booking.show', $business->slug))
            ->assertOk()
            ->assertSee('Reservar por WhatsApp')
            ->assertSee('https://wa.me/573113302090', false);
    }

    public function test_sharing_center_shows_links_qr_messages_and_checklist(): void
    {
        [$user, $business] = $this->tenantUser();
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 30, 'price_cents' => 7000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Laura Mora', 'is_active' => true]);
        $service->professionals()->syncWithPivotValues([$professional->id], ['business_id' => $business->id]);
        $this->openWeekday($business, 1);
        $business->settings()->firstOrCreate([])->update([
            'public_booking_settings' => ['allow_public_booking' => true],
            'whatsapp_settings' => [
                'enabled' => true,
                'phone' => '573113302090',
                'entry_message' => 'Hola, quiero agendar una cita',
                'mode' => 'link',
            ],
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('sharing.index'))
            ->assertOk()
            ->assertSee('Listo para compartir')
            ->assertSee(route('public-booking.show', $business->slug))
            ->assertSee('https://wa.me/573113302090', false)
            ->assertSee('QR pagina publica')
            ->assertSee('Mensajes sugeridos')
            ->assertSee('Checklist de activacion');
    }

    public function test_whatsapp_activation_request_can_be_submitted(): void
    {
        [$user, $business] = $this->tenantUser();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('whatsapp-activation.create'))
            ->assertOk()
            ->assertSee('Solicita WhatsApp automatico')
            ->assertSee('Activacion administrada');

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('whatsapp-activation.store'), [
                'commercial_name' => 'Clinica Demo',
                'legal_name' => 'Clinica Demo SAS',
                'tax_id' => '900123456',
                'country' => 'Colombia',
                'city' => 'Bogota',
                'address' => 'Calle 10 # 20-30',
                'industry' => 'Fisioterapia',
                'website_or_instagram' => '@clinicademo',
                'public_email' => 'hola@clinicademo.test',
                'public_phone' => '6011234567',
                'responsible_name' => 'Laura Mora',
                'responsible_role' => 'Administradora',
                'responsible_email' => 'laura@clinicademo.test',
                'responsible_phone' => '+57 300 111 2233',
                'whatsapp_number' => '+57 311 330 2090',
                'verification_method' => 'both',
                'uses_whatsapp_business' => 1,
                'whatsapp_display_name' => 'Clinica Demo',
                'whatsapp_description' => 'Centro de fisioterapia y bienestar.',
                'whatsapp_category' => 'Salud y bienestar',
                'business_hours' => 'Lunes a viernes de 8:00 a 18:00',
                'number_owner_confirmed' => 1,
                'managed_activation_accepted' => 1,
                'messaging_costs_accepted' => 1,
                'client_notes' => 'Queremos activar el flujo de reservas.',
            ])
            ->assertRedirect(route('whatsapp-activation.create'));

        $this->assertDatabaseHas('whatsapp_activation_requests', [
            'business_id' => $business->id,
            'commercial_name' => 'Clinica Demo',
            'whatsapp_number' => '+57 311 330 2090',
            'status' => WhatsAppActivationRequest::STATUS_SUBMITTED,
            'number_owner_confirmed' => true,
            'managed_activation_accepted' => true,
            'messaging_costs_accepted' => true,
        ]);
    }

    public function test_public_booking_creates_client_and_appointment(): void
    {
        config([
            'mail.booking_from.address' => 'notificaciones@trebbia.app',
            'mail.booking_from.name' => 'Notificaciones TREBBIA',
        ]);
        [, $business] = $this->tenantUser();
        $business->update(['status' => 'active']);
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'public_booking_settings' => [
                'allow_public_booking' => true,
                'require_manual_confirmation' => true,
            ],
            'notification_preferences' => [
                'email' => true,
                'whatsapp' => false,
            ],
        ]);
        $service = $business->services()->create(['name' => 'Consulta publica', 'duration_minutes' => 60, 'price_cents' => 12000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Publica', 'is_active' => true]);
        $service->professionals()->syncWithPivotValues([$professional->id], ['business_id' => $business->id]);
        $this->openWeekday($business, 1);

        $this->get(route('public-booking.show', [
            $business->slug,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'date' => '2026-09-07',
        ]))
            ->assertOk()
            ->assertSee('Consulta publica')
            ->assertSee('Dra. Publica')
            ->assertSee('professionalOptionsByService', false)
            ->assertSee('09:00');

        Mail::fake();

        $this->post(route('public-booking.store', $business->slug), [
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'date' => '2026-09-07',
            'starts_at' => '09:00:00',
            'client_name' => 'Cliente Web',
            'client_email' => 'clienteweb@example.com',
            'client_phone' => '3004445566',
            'notes' => 'Primera reserva desde la web.',
        ])->assertRedirect();

        Mail::assertSent(AppointmentTransactionalNotification::class, function (AppointmentTransactionalNotification $mail): bool {
            return $mail->event === 'booking_requested'
                && $mail->recipientType === 'business'
                && $mail->hasTo('owner@example.com')
                && $mail->envelope()->from->address === 'notificaciones@trebbia.app'
                && $mail->envelope()->from->name === 'Notificaciones TREBBIA'
                && $mail->reservation instanceof BookingRequest;
        });

        $this->assertDatabaseHas('clients', [
            'business_id' => $business->id,
            'name' => 'Cliente Web',
            'email' => 'clienteweb@example.com',
        ]);
        $this->assertDatabaseHas('booking_requests', [
            'business_id' => $business->id,
            'professional_id' => $professional->id,
            'service_id' => $service->id,
            'status' => BookingRequest::STATUS_PENDING,
            'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
        ]);
        $this->assertDatabaseMissing('appointments', [
            'business_id' => $business->id,
            'professional_id' => $professional->id,
            'service_id' => $service->id,
            'starts_at' => '2026-09-07 09:00:00',
        ]);
    }

    public function test_invalid_date_filters_show_a_recoverable_message(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update([
            'public_booking_settings' => ['allow_public_booking' => true],
        ]);
        $this->actingAs($user)->withSession(['business_id' => $business->id]);
        $this->get(route('agenda.index', ['date' => '2026-02-30']))->assertOk()->assertSee('La fecha de Agenda no es válida');
        $this->get(route('reports.index', ['start_date' => 'inválida']))->assertOk()->assertSee('Una fecha del reporte no es válida');
        $this->get(route('public-booking.show', ['business' => $business->slug, 'date' => '2026-02-30']))
            ->assertOk()->assertSee('La fecha no es válida');
    }

    public function test_public_booking_plan_limits_do_not_suggest_other_times(): void
    {
        [, $business] = $this->tenantUser();
        config(['trebbia.trial.limits.monthly_appointments' => 0]);
        $business->settings()->firstOrCreate([])->update([
            'public_booking_settings' => ['allow_public_booking' => true, 'require_manual_confirmation' => false],
        ]);
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Profesional', 'is_active' => true]);
        $response = $this->post(route('public-booking.store', $business->slug), [
            'service_id' => $service->id, 'professional_id' => $professional->id, 'date' => '2026-09-07',
            'starts_at' => '10:00', 'client_name' => 'Paciente de prueba',
        ]);
        $response->assertSessionHasErrors(['booking' => 'Por ahora no podemos confirmar tu reserva en línea. Contacta al negocio para coordinar tu cita.'])
            ->assertSessionHas('booking_alternatives', []);
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_public_booking_can_confirm_automatically_from_settings(): void
    {
        [, $business] = $this->tenantUser();
        $business->update(['status' => 'active']);
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'public_booking_settings' => [
                'allow_public_booking' => true,
                'require_manual_confirmation' => false,
            ],
            'notification_preferences' => [
                'email' => true,
                'whatsapp' => false,
            ],
        ]);
        $service = $business->services()->create(['name' => 'Consulta automatica', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dr. Automatico', 'is_active' => true]);
        $this->openWeekday($business, 1);

        Mail::fake();

        $confirmation = $this->post(route('public-booking.store', $business->slug), [
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'date' => '2026-09-07',
            'starts_at' => '10:00',
            'client_name' => 'Cliente Confirmado',
            'client_email' => 'confirmado@example.com',
        ])->assertRedirect();

        $this->get($confirmation->headers->get('Location'))->assertOk()->assertSee('Agregar a mi calendario');

        Mail::assertSent(AppointmentTransactionalNotification::class, function (AppointmentTransactionalNotification $mail): bool {
            return $mail->event === 'public_appointment_confirmed'
                && $mail->recipientType === 'business'
                && $mail->hasTo('owner@example.com')
                && $mail->reservation instanceof Appointment;
        });

        Mail::assertSent(AppointmentTransactionalNotification::class, function (AppointmentTransactionalNotification $mail): bool {
            return $mail->event === 'appointment_confirmed'
                && $mail->recipientType === 'client'
                && $mail->hasTo('confirmado@example.com')
                && str_contains($mail->render(), 'Agregar a mi calendario')
                && $mail->reservation instanceof Appointment;
        });

        $this->assertDatabaseHas('appointments', [
            'business_id' => $business->id,
            'status' => 'confirmed',
        ]);
    }

    public function test_calendar_export_is_private_signed_and_tracks_the_current_appointment(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-01 12:00:00', 'UTC'));
        [, $business] = $this->tenantUser();
        [, $other] = $this->tenantUser('Otro calendario', 'other-calendar@example.com');
        $business->update(['timezone' => 'America/Bogota']);
        $client = $business->clients()->create(['name' => 'Nombre reservado']);
        $service = $business->services()->create(['name' => 'Servicio sensible', 'duration_minutes' => 60]);
        $professional = $business->professionals()->create(['name' => 'Profesional']);
        $appointment = $business->appointments()->create([
            'client_id' => $client->id, 'service_id' => $service->id, 'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 23:30:00', 'ends_at' => '2026-09-08 00:30:00', 'status' => 'confirmed',
        ]);
        $calendar = \App\Support\AppointmentCalendar::link($business, $appointment);
        $download = \App\Support\AppointmentCalendar::link($business, $appointment, download: true);
        $params = ['business' => $business->slug, 'appointment' => $appointment->id];
        $this->get(route('public-booking.confirmation', $params))->assertForbidden();
        $this->get(route('public-booking.calendar.show', $params))->assertForbidden();
        $this->get($calendar.'&changed=1')->assertForbidden();
        $this->get(\App\Support\AppointmentCalendar::link($other, $appointment))->assertNotFound();
        $this->get($calendar)->assertOk()->assertSee('07/09/2026 23:30')->assertSee('08/09/2026 00:30')
            ->assertSee('dates=20260908T043000Z%2F20260908T053000Z')->assertDontSee('Nombre reservado');
        $file = $this->get($download)->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=UTF-8')
            ->assertSee("DTSTART:20260908T043000Z\r\nDTEND:20260908T053000Z", false)
            ->assertSee('TRIGGER:-PT15M')->assertDontSee('Servicio sensible')->getContent();
        preg_match('/^UID:(.+)\r$/m', $file, $uid);

        $appointment->update(['starts_at' => '2026-09-09 09:00:00', 'ends_at' => '2026-09-09 10:00:00']);
        $this->get($download)->assertOk()->assertSee('DTSTART:20260909T140000Z')->assertSee('UID:'.$uid[1]);
        $appointment->update(['status' => 'cancelled']);
        $this->get($calendar)->assertOk()->assertSee('Cita cancelada')->assertDontSee('Descargar archivo');
        $this->get($download)->assertNotFound();

        $this->travelTo(CarbonImmutable::parse('2026-09-17 12:00:00', 'UTC'));
        $this->get($calendar)->assertForbidden();
    }

    public function test_booking_mail_agenda_and_database_use_each_business_local_clock(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-22 02:00:00', 'UTC'));

        foreach (['America/Bogota', 'America/Mexico_City', 'Europe/Madrid', 'America/Bogota'] as $index => $zone) {
            [$owner, $business] = $this->tenantUser('Agenda '.$index, "timezone-{$index}@example.com");
            $business->update(['timezone' => $zone, 'status' => 'active']);
            $business->settings()->firstOrCreate([])->update([
                'slot_interval_minutes' => 30,
                'booking_notice_minutes' => 0,
                'public_booking_settings' => ['allow_public_booking' => true, 'require_manual_confirmation' => $index === 1],
                'notification_preferences' => ['email' => true],
            ]);
            $service = $business->services()->create(['name' => 'Consulta Horaria', 'duration_minutes' => 60, 'is_active' => true]);
            $professional = $business->professionals()->create(['name' => 'Profesional Horario', 'is_active' => true]);
            $this->openWeekday($business, 1);
            $this->openWeekday($business, 2);
            $evening = $index < 2;
            $date = $evening ? '2026-09-21' : '2026-09-22';
            if ($evening) {
                $business->schedules()->where('weekday', 1)->update(['closes_at' => '23:59:00']);
            }
            $time = $evening ? '22:30' : '09:00';
            $end = $evening ? '23:30' : '10:00';
            Mail::fake();

            $this->post(route('public-booking.store', $business->slug), [
                'service_id' => $service->id,
                'professional_id' => $professional->id,
                'date' => $date,
                'starts_at' => $time,
                'client_name' => 'Cliente Horario',
                'client_email' => "cliente-{$index}@example.com",
            ])->assertRedirect()->assertSessionHasNoErrors();

            $this->actingAs($owner);
            if ($index === 1) {
                $bookingRequest = $business->bookingRequests()->firstOrFail();
                $this->assertSame("$date $time:00", $bookingRequest->getRawOriginal('starts_at'));
                Mail::assertSent(AppointmentTransactionalNotification::class, fn ($mail) => $mail->event === 'booking_requested'
                    && str_contains($mail->render(), "$time - $end"));
                $this->patch(route('booking-requests.accept', $bookingRequest))->assertRedirect();
            } else {
                Mail::assertSent(AppointmentTransactionalNotification::class, fn ($mail) => $mail->event === 'public_appointment_confirmed'
                    && str_contains($mail->render(), "$time - $end"));
            }

            $appointment = $business->appointments()->firstOrFail();
            $this->assertSame("$date $time:00", $appointment->getRawOriginal('starts_at'));
            $this->assertSame("$date $end:00", $appointment->getRawOriginal('ends_at'));
            Mail::assertSent(AppointmentTransactionalNotification::class, fn ($mail) => $mail->event === 'appointment_confirmed'
                && str_contains($mail->render(), "$time - $end"));
            $agenda = $index === 3 ? route('agenda.index', ['date' => $date]) : route('agenda.index');
            $this->get($agenda)->assertOk()->assertSee('Cliente Horario')->assertSee($time)->assertSee($end);

            Mail::fake();
            $this->patch(route('agenda.reschedule', $appointment), ['date' => '2026-09-22', 'starts_at' => '11:00'])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('2026-09-22 11:00:00', $appointment->fresh()->getRawOriginal('starts_at'));
            Mail::assertSent(AppointmentTransactionalNotification::class, fn ($mail) => $mail->event === 'appointment_rescheduled'
                && str_contains($mail->render(), $time) && str_contains($mail->render(), '11:00 - 12:00'));

            $this->post(route('automations.reminders.schedule', $appointment), [
                'channel' => 'email',
                'scheduled_for' => '2026-09-22T08:30',
            ])->assertRedirect()->assertSessionHasNoErrors();
            $reminder = $appointment->reminders()->firstOrFail();
            $this->assertSame('2026-09-22 08:30:00', $reminder->getRawOriginal('scheduled_for'));
            $this->assertStringContainsString('22/09/2026 a las 11:00', $reminder->message_snapshot);
            $this->delete(route('agenda.destroy', $appointment))->assertRedirect();
            Mail::assertSent(AppointmentTransactionalNotification::class, fn ($mail) => $mail->event === 'appointment_cancelled'
                && str_contains($mail->render(), '11:00 - 12:00'));
        }
    }

    public function test_dst_slots_skip_missing_and_repeated_local_hours(): void
    {
        [, $business] = $this->tenantUser();
        $business->update(['timezone' => 'America/New_York']);
        $business->settings()->firstOrCreate([])->update(['booking_notice_minutes' => 0, 'slot_interval_minutes' => 30]);
        $service = $business->services()->create(['name' => 'Consulta DST', 'duration_minutes' => 60, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Profesional DST', 'is_active' => true]);
        $this->openWeekday($business, 7);
        $business->schedules()->where('weekday', 7)->update(['opens_at' => '00:00:00', 'closes_at' => '05:00:00']);
        $engine = app(BookingEngine::class);
        $slots = fn ($date) => $engine->availableSlots($business, $service, $professional->id, CarbonImmutable::parse($date, $business->timezone))->map->format('H:i')->all();
        $this->assertNotContains('02:30', $slots('2027-03-14'));
        $this->assertContains('03:30', $slots('2027-03-14'));
        $this->assertNotContains('01:30', $slots('2027-11-07'));
        $this->assertContains('02:30', $slots('2027-11-07'));
        $start = \App\Support\BookingTime::local('2027-03-14', '01:30', $business->timezone);
        $this->assertSame('03:30', \App\Support\BookingTime::finish($start, 60)->format('H:i'));
        foreach (['2027-03-14' => '02:30', '2027-11-07' => '01:30'] as $day => $time) {
            $this->post(route('agenda.store'), [
                'service_id' => $service->id, 'professional_id' => $professional->id,
                'date' => $day, 'starts_at' => $time, 'status' => Appointment::STATUS_CONFIRMED,
            ])->assertSessionHasErrors('starts_at');
        }
        $this->assertSame(0, $business->appointments()->count());
    }

    public function test_overnight_appointment_keeps_both_local_dates_and_blocks_the_next_day(): void
    {
        [, $business] = $this->tenantUser();
        $business->update(['timezone' => 'America/Mexico_City']);
        $business->settings()->firstOrCreate([])->update(['booking_notice_minutes' => 0, 'slot_interval_minutes' => 30]);
        $service = $business->services()->create(['name' => 'Consulta nocturna', 'duration_minutes' => 60, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Profesional nocturno', 'is_active' => true]);
        $engine = app(BookingEngine::class);
        $appointment = $engine->createAppointment($business, [
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => CarbonImmutable::parse('2027-01-05T05:30:00Z'),
            'status' => Appointment::STATUS_CONFIRMED,
        ])->fresh();

        $this->assertSame('2027-01-04 23:30:00', $appointment->getRawOriginal('starts_at'));
        $this->assertSame('2027-01-05 00:30:00', $appointment->getRawOriginal('ends_at'));
        $this->assertSame(2, AppointmentSlotLock::where('business_id', $business->id)->count());
        $this->assertContains('El profesional ya tiene una cita en ese horario.', $engine->validateSlot(
            $business, $service, CarbonImmutable::parse('2027-01-05 00:00', $business->timezone), $professional->id,
        ));
        $mail = new AppointmentTransactionalNotification($business, $appointment, 'appointment_confirmed', 'client');
        $this->assertStringContainsString('23:30 - 05/01/2027 00:30', $mail->render());
    }

    public function test_public_booking_retries_do_not_duplicate_the_same_appointment(): void
    {
        [, $business] = $this->tenantUser();
        $business->update(['status' => 'active']);
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'public_booking_settings' => [
                'allow_public_booking' => true,
                'require_manual_confirmation' => true,
            ],
            'notification_preferences' => [
                'email' => true,
                'whatsapp' => false,
            ],
        ]);
        $service = $business->services()->create(['name' => 'Consulta idempotente', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Idempotencia', 'is_active' => true]);
        $this->openWeekday($business, 1);
        $payload = [
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'date' => '2026-09-07',
            'starts_at' => '10:00',
            'client_name' => 'Cliente Doble Click',
            'client_email' => 'doble@example.com',
            'client_phone' => '3005556677',
        ];

        $this->post(route('public-booking.store', $business->slug), $payload)->assertRedirect();
        $this->post(route('public-booking.store', $business->slug), $payload)->assertRedirect();

        $this->assertSame(1, $business->bookingRequests()->where('starts_at', '2026-09-07 10:00:00')->count());
        $this->assertSame(0, $business->appointments()->where('starts_at', '2026-09-07 10:00:00')->count());
        $this->assertDatabaseCount('appointment_slot_locks', 0);
    }

    public function test_pending_booking_request_can_be_accepted_into_confirmed_appointment(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->update(['status' => 'active']);
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'public_booking_settings' => [
                'allow_public_booking' => true,
                'require_manual_confirmation' => true,
            ],
            'notification_preferences' => [
                'email' => true,
                'whatsapp' => false,
            ],
        ]);
        $service = $business->services()->create(['name' => 'Consulta pendiente', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Pendiente', 'is_active' => true]);
        $this->openWeekday($business, 1);

        $this->post(route('public-booking.store', $business->slug), [
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'date' => '2026-09-07',
            'starts_at' => '11:00',
            'client_name' => 'Cliente Por Aprobar',
            'client_email' => 'aprobar@example.com',
        ])->assertRedirect();

        $bookingRequest = $business->bookingRequests()->firstOrFail();
        Mail::fake();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Requiere tu atencion')
            ->assertSee('Cliente Por Aprobar');

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->patch(route('booking-requests.accept', $bookingRequest))
            ->assertRedirect(route('agenda.index', ['date' => '2026-09-07']));

        Mail::assertSent(AppointmentTransactionalNotification::class, function (AppointmentTransactionalNotification $mail): bool {
            return $mail->event === 'appointment_confirmed'
                && $mail->recipientType === 'client'
                && $mail->hasTo('aprobar@example.com')
                && $mail->reservation instanceof Appointment;
        });

        $this->assertDatabaseHas('booking_requests', [
            'id' => $bookingRequest->id,
            'status' => BookingRequest::STATUS_ACCEPTED,
            'decided_by' => $user->id,
        ]);
        $this->assertDatabaseHas('appointments', [
            'business_id' => $business->id,
            'professional_id' => $professional->id,
            'service_id' => $service->id,
            'status' => Appointment::STATUS_CONFIRMED,
            'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
        ]);
    }

    public function test_rejected_booking_request_notifies_client(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->update(['status' => 'active']);
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'public_booking_settings' => [
                'allow_public_booking' => true,
                'require_manual_confirmation' => true,
            ],
            'notification_preferences' => [
                'email' => true,
                'whatsapp' => false,
            ],
        ]);
        $service = $business->services()->create(['name' => 'Consulta rechazo', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Rechazo', 'is_active' => true]);
        $this->openWeekday($business, 1);

        $this->post(route('public-booking.store', $business->slug), [
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'date' => '2026-09-07',
            'starts_at' => '12:00',
            'client_name' => 'Cliente Rechazado',
            'client_email' => 'rechazado@example.com',
        ])->assertRedirect();

        $bookingRequest = $business->bookingRequests()->firstOrFail();
        Mail::fake();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->patch(route('booking-requests.reject', $bookingRequest), [
                'decision_notes' => 'No hay disponibilidad real.',
            ])
            ->assertRedirect();

        Mail::assertSent(AppointmentTransactionalNotification::class, function (AppointmentTransactionalNotification $mail): bool {
            return $mail->event === 'booking_rejected'
                && $mail->recipientType === 'client'
                && $mail->hasTo('rechazado@example.com')
                && $mail->reservation instanceof BookingRequest;
        });

        $this->assertDatabaseHas('booking_requests', [
            'id' => $bookingRequest->id,
            'status' => BookingRequest::STATUS_REJECTED,
        ]);
    }

    public function test_accepting_booking_request_revalidates_availability_before_creating_appointment(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->update(['status' => 'active']);
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'public_booking_settings' => [
                'allow_public_booking' => true,
                'require_manual_confirmation' => true,
            ],
        ]);
        $service = $business->services()->create(['name' => 'Consulta revalidada', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Revalida', 'is_active' => true]);
        $this->openWeekday($business, 1);

        $bookingRequest = app(BookingEngine::class)->createBookingRequest($business, [
            'client_id' => $business->clients()->create(['name' => 'Cliente Espera', 'is_active' => true])->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => CarbonImmutable::parse('2026-09-07 09:00', $business->timezone),
            'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
            'source_reference' => 'public:espera',
        ]);
        app(BookingEngine::class)->createAppointment($business, [
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => CarbonImmutable::parse('2026-09-07 09:00', $business->timezone),
            'status' => Appointment::STATUS_CONFIRMED,
            'source_channel' => Appointment::SOURCE_INTERNAL,
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->from(route('dashboard'))
            ->patch(route('booking-requests.accept', $bookingRequest))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('booking_request')
            ->assertSessionHas('booking_request_alternatives', ['07/09/2026 10:00', '07/09/2026 10:30', '07/09/2026 11:00', '07/09/2026 11:30', '07/09/2026 12:00']);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('El horario que solicitas ya esta tomado')
            ->assertSee('Opciones disponibles: 07/09/2026 10:00')
            ->assertSee('El horario solicitado ya esta tomado')
            ->assertSee('Proponer 07/09 10:00')
            ->assertDontSee('[{')
            ->assertDontSee('same_day');

        $this->assertDatabaseHas('booking_requests', [
            'id' => $bookingRequest->id,
            'status' => BookingRequest::STATUS_PENDING,
            'appointment_id' => null,
        ]);
        $this->assertSame(1, $business->appointments()->where('starts_at', '2026-09-07 09:00:00')->count());
    }

    public function test_conflicted_booking_request_shows_actionable_alternatives_without_hiding_other_requests(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-14 09:00', 'America/Bogota'));

        [$user, $business] = $this->tenantUser();
        $business->update(['status' => 'active']);
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'public_booking_settings' => [
                'allow_public_booking' => true,
                'require_manual_confirmation' => true,
            ],
        ]);
        $service = $business->services()->create(['name' => 'Fisioterapia avanzada', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Laura Agenda', 'is_active' => true]);
        $this->openWeekday($business, 1);

        $clientA = $business->clients()->create(['name' => 'Cliente A']);
        $clientB = $business->clients()->create(['name' => 'Cliente B']);
        $clientC = $business->clients()->create(['name' => 'Cliente C']);
        $engine = app(BookingEngine::class);

        $requestA = $engine->createBookingRequest($business, [
            'client_id' => $clientA->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => CarbonImmutable::parse('2026-09-21 09:00', $business->timezone),
            'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
            'source_reference' => 'public:a',
        ]);
        $requestB = $engine->createBookingRequest($business, [
            'client_id' => $clientB->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => CarbonImmutable::parse('2026-09-21 09:30', $business->timezone),
            'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
            'source_reference' => 'public:b',
        ]);
        $requestC = $engine->createBookingRequest($business, [
            'client_id' => $clientC->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => CarbonImmutable::parse('2026-09-21 10:00', $business->timezone),
            'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
            'source_reference' => 'public:c',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->patch(route('booking-requests.accept', $requestA))
            ->assertRedirect();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('agenda.index', ['date' => '2026-09-21']))
            ->assertOk()
            ->assertSee('Cliente B')
            ->assertSee('El horario solicitado ya no esta disponible')
            ->assertSee('Proponer 21/09 10:00')
            ->assertSee('Cliente C');

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->patch(route('booking-requests.accept', $requestC))
            ->assertRedirect(route('agenda.index', ['date' => '2026-09-21']));

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('agenda.index', ['date' => '2026-09-21']))
            ->assertOk()
            ->assertSee('Cliente B')
            ->assertDontSee('Proponer 21/09 10:00')
            ->assertSee('Proponer 21/09 11:00');

        $this->assertDatabaseHas('booking_requests', ['id' => $requestB->id, 'status' => BookingRequest::STATUS_PENDING]);
        $this->assertDatabaseHas('booking_requests', ['id' => $requestC->id, 'status' => BookingRequest::STATUS_ACCEPTED]);
    }

    public function test_booking_request_can_store_alternative_proposal_without_confirming(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-20 09:00', 'America/Bogota'));
        [$user, $business] = $this->tenantUser();
        $business->update(['status' => 'active']);
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'notification_preferences' => [
                'email' => true,
                'whatsapp' => false,
            ],
        ]);
        $service = $business->services()->create(['name' => 'Consulta propuesta', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Propuesta', 'is_active' => true]);
        $this->openWeekday($business, 1);
        $bookingRequest = app(BookingEngine::class)->createBookingRequest($business, [
            'client_id' => $business->clients()->create(['name' => 'Cliente Propuesta', 'email' => 'propuesta@example.com'])->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => CarbonImmutable::parse('2026-09-21 09:30', $business->timezone),
            'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
            'source_reference' => 'public:propuesta',
        ]);

        app(BookingEngine::class)->createAppointment($business, [
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => CarbonImmutable::parse('2026-09-21 09:00', $business->timezone),
            'status' => Appointment::STATUS_CONFIRMED,
            'source_channel' => Appointment::SOURCE_INTERNAL,
        ]);

        Mail::fake();

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->patch(route('booking-requests.propose', $bookingRequest), [
                'date' => '2026-09-21',
                'starts_at' => '10:00',
                'professional_id' => $professional->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        Mail::assertSent(AppointmentTransactionalNotification::class, function (AppointmentTransactionalNotification $mail): bool {
            return $mail->event === 'booking_alternative_proposed'
                && $mail->hasTo('propuesta@example.com')
                && str_contains($mail->actions['confirm_url'], '/propuesta/confirmar')
                && str_contains($mail->actions['reject_url'], '/propuesta/rechazar')
                && str_contains($mail->render(), '21/09/2026 10:00')
                && str_contains($mail->render(), '21/09/2026 09:30');
        });

        $bookingRequest->refresh();
        $this->assertSame(BookingRequest::STATUS_PENDING, $bookingRequest->status);
        $this->assertNull($bookingRequest->appointment_id);
        $this->assertSame('proposed', $bookingRequest->source_metadata['alternative_proposal']['status']);
        $this->assertSame($professional->id, $bookingRequest->source_metadata['alternative_proposal']['professional_id']);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Todo en orden')
            ->assertDontSee('Cliente Propuesta')
            ->assertDontSee('Proponer 21/09 10:00');
    }

    public function test_client_can_confirm_alternative_proposal_from_signed_email_link(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-20 09:00', 'America/Bogota'));
        [, $business] = $this->tenantUser();
        $staff = User::factory()->create();
        $business->businessUsers()->create(['user_id' => $staff->id, 'role' => BusinessUser::ROLE_RECEPTIONIST, 'is_active' => true]);
        $assigned = User::factory()->create();
        $unassigned = User::factory()->create();
        foreach ([$assigned, $unassigned] as $member) {
            $business->businessUsers()->create(['user_id' => $member->id, 'role' => BusinessUser::ROLE_PROFESSIONAL, 'is_active' => true]);
        }
        $business->update(['status' => 'active', 'timezone' => 'America/Mexico_City']);
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'notification_preferences' => [
                'email' => true,
                'whatsapp' => false,
            ],
        ]);
        $service = $business->services()->create(['name' => 'Consulta confirmable', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Confirmable', 'is_active' => true, 'user_id' => $assigned->id]);
        $this->openWeekday($business, 1);

        $bookingRequest = app(BookingEngine::class)->createBookingRequest($business, [
            'client_id' => $business->clients()->create(['name' => 'Cliente Confirma', 'email' => 'confirma@example.com'])->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => CarbonImmutable::parse('2026-09-21 09:30', $business->timezone),
            'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
            'source_reference' => 'public:confirma',
            'source_metadata' => [
                'alternative_proposal' => [
                    'original_starts_at' => CarbonImmutable::parse('2026-09-21 09:30', $business->timezone)->toISOString(),
                    'proposed_starts_at' => CarbonImmutable::parse('2026-09-21 10:00', $business->timezone)->toISOString(),
                    'professional_id' => $professional->id,
                    'proposed_by' => null,
                    'proposed_at' => now()->toISOString(),
                    'status' => 'proposed',
                ],
            ],
        ]);

        app(BookingEngine::class)->createAppointment($business, [
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => CarbonImmutable::parse('2026-09-21 09:00', $business->timezone),
            'status' => Appointment::STATUS_CONFIRMED,
            'source_channel' => Appointment::SOURCE_INTERNAL,
        ]);

        Mail::fake();

        $link = URL::temporarySignedRoute('public-booking.proposal.confirm', now()->addDay(), [
            'business' => $business->slug,
            'bookingRequest' => $bookingRequest->id,
        ]);
        $this->get($link)->assertRedirect();

        $bookingRequest->refresh();
        $this->assertSame(BookingRequest::STATUS_ACCEPTED, $bookingRequest->status);
        $this->assertSame('client_confirmed', $bookingRequest->source_metadata['alternative_proposal']['status']);
        $this->assertDatabaseHas('appointments', [
            'business_id' => $business->id,
            'client_id' => $bookingRequest->client_id,
            'professional_id' => $professional->id,
            'service_id' => $service->id,
            'starts_at' => '2026-09-21 10:00:00',
            'status' => Appointment::STATUS_CONFIRMED,
        ]);
        Mail::assertSent(AppointmentTransactionalNotification::class, function (AppointmentTransactionalNotification $mail): bool {
            return $mail->event === 'booking_alternative_accepted'
                && $mail->recipientType === 'client'
                && $mail->hasTo('confirma@example.com')
                && str_contains($mail->render(), '10:00 - 11:00');
        });
        Mail::assertSent(AppointmentTransactionalNotification::class, fn ($mail) => $mail->event === 'booking_alternative_accepted'
            && $mail->recipientType === 'business' && $mail->hasTo($business->owner->email)
            && str_contains($mail->render(), '10:00 - 11:00'));
        $this->get($link)->assertSee('Esta propuesta ya fue gestionada');
        Mail::assertSentCount(2);
        $this->assertSame(3, BookingNotification::where('type', BookingNotification::ACCEPTED)->count());
        $this->assertDatabaseMissing('booking_notifications', ['user_id' => $unassigned->id]);
        $ownerNotice = BookingNotification::where('user_id', $business->owner->id)->where('type', BookingNotification::ACCEPTED)->firstOrFail();
        $this->actingAs($staff)->get(route('booking-notifications.index'))
            ->assertOk()->assertSee('Notificaciones (2 sin leer)')->assertSee('21/09/2026 10:00');
        $this->patch(route('booking-notifications.read', $ownerNotice))->assertNotFound();
        $this->patch(route('booking-notifications.read-all'))->assertRedirect();
        $this->assertNull($ownerNotice->fresh()->read_at);
        $this->get(route('booking-notifications.index'))->assertOk()->assertSee('Notificaciones (0 sin leer)');
        $this->actingAs($assigned)->get(route('booking-notifications.index', ['type' => BookingNotification::REJECTED]))
            ->assertOk()->assertSee('No hay notificaciones para mostrar');
        [$otherOwner] = $this->tenantUser('Otro negocio', 'otro-negocio@example.com');
        $this->actingAs($otherOwner)->get(route('booking-notifications.show', $ownerNotice))->assertNotFound();
    }

    public function test_client_can_reject_alternative_proposal_from_signed_email_link(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-20 09:00', 'America/Bogota'));
        [, $business] = $this->tenantUser();
        $business->update(['status' => 'active', 'timezone' => 'Europe/Madrid']);
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'notification_preferences' => ['email' => true],
        ]);
        $service = $business->services()->create(['name' => 'Consulta rechazable', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Rechazable', 'is_active' => true]);
        $this->openWeekday($business, 1);

        $bookingRequest = app(BookingEngine::class)->createBookingRequest($business, [
            'client_id' => $business->clients()->create(['name' => 'Cliente Rechaza', 'email' => 'rechaza@example.com'])->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => CarbonImmutable::parse('2026-09-21 09:30', $business->timezone),
            'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
            'source_reference' => 'public:rechaza',
            'source_metadata' => [
                'alternative_proposal' => [
                    'original_starts_at' => CarbonImmutable::parse('2026-09-21 09:30', $business->timezone)->toISOString(),
                    'proposed_starts_at' => CarbonImmutable::parse('2026-09-21 10:00', $business->timezone)->toISOString(),
                    'professional_id' => $professional->id,
                    'proposed_by' => null,
                    'proposed_at' => now()->toISOString(),
                    'status' => 'proposed',
                ],
            ],
        ]);

        Mail::fake();
        $link = URL::temporarySignedRoute('public-booking.proposal.reject', now()->addDay(), [
            'business' => $business->slug,
            'bookingRequest' => $bookingRequest->id,
        ]);
        $this->get($link)
            ->assertOk()
            ->assertSee('Respuesta recibida')
            ->assertSee('Registramos que no puedes asistir');

        $bookingRequest->refresh();
        $this->assertSame(BookingRequest::STATUS_REJECTED, $bookingRequest->status);
        $this->assertSame('client_rejected', $bookingRequest->source_metadata['alternative_proposal']['status']);
        $this->assertNull($bookingRequest->appointment_id);
        $notice = BookingNotification::where('booking_request_id', $bookingRequest->id)->where('type', BookingNotification::REJECTED)->firstOrFail();
        $this->assertSame(BookingNotification::REJECTED, $notice->type);
        Mail::assertSent(AppointmentTransactionalNotification::class, fn ($mail) => $mail->event === 'booking_alternative_rejected'
            && $mail->recipientType === 'business' && $mail->hasTo($business->owner->email));
        Mail::assertSent(AppointmentTransactionalNotification::class, fn ($mail) => $mail->event === 'booking_alternative_rejected'
            && $mail->recipientType === 'client' && $mail->hasTo('rechaza@example.com')
            && str_contains($mail->render(), '21/09/2026 10:00'));
        $this->get($link)->assertSee('Esta propuesta ya fue gestionada');
        Mail::assertSentCount(2);
        $this->actingAs($business->owner)->get(route('booking-notifications.show', $notice))
            ->assertOk()->assertSee('Cliente rechazó el horario')->assertDontSee('Ver cita');
        $this->patch(route('booking-notifications.read', $notice))->assertRedirect();
        $this->assertNotNull($notice->fresh()->read_at);

        $retry = $bookingRequest->replicate();
        $metadata = $retry->source_metadata;
        $metadata['alternative_proposal']['status'] = 'proposed';
        $retry->forceFill([
            'status' => BookingRequest::STATUS_PENDING,
            'idempotency_key' => null,
            'source_metadata' => $metadata,
        ])->save();

        Mail::shouldReceive('to')->twice()->andThrow(new \RuntimeException('SMTP unavailable'));
        $this->get(URL::temporarySignedRoute('public-booking.proposal.reject', now()->addDay(), [
            'business' => $business->slug,
            'bookingRequest' => $retry->id,
        ]))->assertOk();
        $this->assertDatabaseHas('booking_notifications', [
            'booking_request_id' => $retry->id,
            'user_id' => $business->owner->id,
            'type' => BookingNotification::REJECTED,
        ]);
    }

    public function test_booking_engine_returns_available_slots_and_respects_blocked_times(): void
    {
        [, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
        ]);
        $service = $business->services()->create(['name' => 'Reserva central', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dra. Motor', 'is_active' => true]);
        $this->openWeekday($business, 1);

        BlockedTime::create([
            'business_id' => $business->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 09:00:00',
            'ends_at' => '2026-09-07 10:00:00',
            'reason' => 'Reunion interna',
        ]);

        $engine = app(BookingEngine::class);
        $slots = $engine->availableSlots($business, $service, $professional->id, CarbonImmutable::parse('2026-09-07', $business->timezone));

        $this->assertNotContains('09:00', $slots->map->format('H:i')->all());
        $this->assertContains('10:00', $slots->map->format('H:i')->all());
    }

    public function test_booking_history_records_requests_rescheduling_cancellations_and_expiry_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-21 09:00', 'America/Bogota'));
        [, $business] = $this->tenantUser();
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Profesional', 'is_active' => true]);
        $this->openWeekday($business, 1);
        $engine = app(BookingEngine::class);
        $attributes = [
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => CarbonImmutable::parse('2026-09-21 14:00', $business->timezone),
            'source_channel' => Appointment::SOURCE_WHATSAPP,
            'source_reference' => 'history-test',
        ];
        $bookingRequest = $engine->createBookingRequest($business, $attributes);
        $this->assertSame($bookingRequest->id, $engine->createBookingRequest($business, $attributes)->id);
        $bookingRequest->update(['source_metadata' => ['alternative_proposal' => [
            'status' => 'proposed',
            'proposed_at' => now()->toISOString(),
            'proposed_starts_at' => $attributes['starts_at']->toISOString(),
            'professional_id' => $professional->id,
        ]]]);
        $this->artisan('booking-proposals:expire')->assertSuccessful();
        $this->assertDatabaseMissing('booking_notifications', ['type' => BookingNotification::EXPIRED]);
        $this->travel(6)->hours();
        $this->artisan('booking-proposals:expire')->assertSuccessful();
        $this->artisan('booking-proposals:expire')->assertSuccessful();
        $this->assertSame('expired', $bookingRequest->fresh()->source_metadata['alternative_proposal']['status']);
        $this->assertTrue($business->bookingRequests()->needingBusinessDecision()->whereKey($bookingRequest->id)->exists());
        $this->assertSame(1, BookingNotification::where('type', BookingNotification::EXPIRED)->count());
        $this->assertSame(1, BookingNotification::where('type', BookingNotification::REQUESTED)->count());

        $appointment = $engine->createAppointment($business, array_replace($attributes, [
            'source_channel' => Appointment::SOURCE_INTERNAL,
            'starts_at' => CarbonImmutable::parse('2026-09-28 10:00', $business->timezone),
            'status' => Appointment::STATUS_CONFIRMED,
        ]));
        $newTime = CarbonImmutable::parse('2026-09-28 11:00', $business->timezone);
        $engine->updateAppointment($appointment, ['starts_at' => $newTime]);
        $engine->updateAppointment($appointment, ['starts_at' => $newTime]);
        $engine->updateAppointment($appointment, ['starts_at' => $newTime, 'status' => Appointment::STATUS_CANCELLED]);
        $engine->archiveAppointment($appointment);

        $this->assertSame(1, BookingNotification::where('type', BookingNotification::RESCHEDULED)->where('appointment_id', $appointment->id)->count());
        $this->assertSame(1, BookingNotification::where('type', BookingNotification::CANCELLED)->where('appointment_id', $appointment->id)->count());
    }

    public function test_booking_engine_creates_day_lock_before_confirming_appointment(): void
    {
        [, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update(['booking_notice_minutes' => 0]);
        $service = $business->services()->create(['name' => 'Reserva con lock', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dr. Lock', 'is_active' => true]);
        $resource = $business->resources()->create(['name' => 'Camilla 1', 'is_active' => true]);
        $this->openWeekday($business, 1);

        app(BookingEngine::class)->createAppointment($business, [
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'resource_id' => $resource->id,
            'starts_at' => CarbonImmutable::parse('2026-09-07 10:00', $business->timezone),
            'status' => 'scheduled',
            'source_channel' => Appointment::SOURCE_PUBLIC_BOOKING,
            'source_reference' => 'public:test-lock',
        ]);

        $this->assertDatabaseHas('appointment_slot_locks', [
            'business_id' => $business->id,
            'lock_date' => '2026-09-07 00:00:00',
            'scope' => 'professional',
            'scope_id' => $professional->id,
        ]);
        $this->assertDatabaseHas('appointment_slot_locks', [
            'business_id' => $business->id,
            'lock_date' => '2026-09-07 00:00:00',
            'scope' => 'resource',
            'scope_id' => $resource->id,
        ]);
        $this->assertDatabaseHas('appointments', [
            'business_id' => $business->id,
            'source_reference' => 'public:test-lock',
            'idempotency_key' => hash('sha256', $business->id.'|'.Appointment::SOURCE_PUBLIC_BOOKING.'|public:test-lock'),
        ]);
    }

    public function test_booking_engine_prevents_creating_appointment_on_blocked_time(): void
    {
        [, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update(['booking_notice_minutes' => 0]);
        $service = $business->services()->create(['name' => 'Reserva bloqueada', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Dr. Bloqueo', 'is_active' => true]);
        $this->openWeekday($business, 1);

        BlockedTime::create([
            'business_id' => $business->id,
            'starts_at' => '2026-09-07 11:00:00',
            'ends_at' => '2026-09-07 12:00:00',
            'reason' => 'Bloqueo general',
        ]);

        $this->expectException(ValidationException::class);

        app(BookingEngine::class)->createAppointment($business, [
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => CarbonImmutable::parse('2026-09-07 11:00', $business->timezone),
            'status' => 'scheduled',
        ]);
    }

    public function test_conversation_manager_stores_whatsapp_contact_messages_and_state(): void
    {
        [, $business] = $this->tenantUser();
        $manager = app(ConversationManager::class);

        $contact = $manager->contactForWhatsapp($business, '573001112233', 'Ana WhatsApp', 'wa-contact-1');
        $conversation = $manager->openConversation($business, $contact);
        $message = $manager->recordIncoming($conversation, [
            'external_message_id' => 'wamid.demo-1',
            'body' => 'Hola, quiero agendar fisioterapia.',
            'payload' => ['type' => 'text'],
            'received_at' => now(),
        ]);
        $duplicate = $manager->recordIncoming($conversation, [
            'external_message_id' => 'wamid.demo-1',
            'body' => 'Mensaje duplicado por reintento.',
        ]);
        $reply = $manager->recordOutgoing($conversation, 'Claro. Que servicio deseas reservar?');
        $state = $manager->updateState($conversation, 'collecting_service', [
            'raw_service' => 'fisioterapia',
        ]);

        $this->assertSame($message->id, $duplicate->id);
        $this->assertSame('queued', $reply->status);
        $this->assertSame('collecting_service', $state->state);
        $this->assertSame(2, $conversation->messages()->count());
        $this->assertDatabaseHas('whatsapp_contacts', [
            'business_id' => $business->id,
            'phone' => '573001112233',
            'external_contact_id' => 'wa-contact-1',
        ]);
        $this->assertDatabaseHas('conversation_states', [
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'state' => 'collecting_service',
        ]);
    }

    public function test_whatsapp_contacts_are_isolated_by_business(): void
    {
        [, $business] = $this->tenantUser();
        [, $otherBusiness] = $this->tenantUser('Otra Clinica', 'otra@example.com');
        $manager = app(ConversationManager::class);

        $contact = $manager->contactForWhatsapp($business, '573001112233', 'Cliente propio');
        $otherContact = $manager->contactForWhatsapp($otherBusiness, '573001112233', 'Cliente ajeno');

        $this->assertNotSame($contact->id, $otherContact->id);
        $this->assertSame($business->id, $contact->business_id);
        $this->assertSame($otherBusiness->id, $otherContact->business_id);
    }

    public function test_whatsapp_simulator_can_complete_a_booking_flow(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->update(['timezone' => 'America/Mexico_City']);
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
        ]);
        $service = $business->services()->create(['name' => 'Fisioterapia', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Laura Mora', 'is_active' => true]);
        $service->professionals()->syncWithPivotValues([$professional->id], ['business_id' => $business->id]);
        $this->openWeekday($business, 1);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->get(route('whatsapp-simulator.index'))
            ->assertOk()
            ->assertSee('WhatsApp demo');

        foreach (['quiero agendar', 'Fisioterapia', 'Laura Mora', '2026-09-07', '09:00'] as $body) {
            $this->actingAs($user)
                ->withSession(['business_id' => $business->id])
                ->post(route('whatsapp-simulator.store'), [
                    'phone' => '573001112233',
                    'name' => 'Ana WhatsApp',
                    'body' => $body,
                ])
                ->assertRedirect();
        }

        $this->assertDatabaseHas('booking_requests', [
            'business_id' => $business->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'source_channel' => Appointment::SOURCE_WHATSAPP,
            'status' => BookingRequest::STATUS_PENDING,
            'starts_at' => '2026-09-07 09:00:00',
            'ends_at' => '2026-09-07 10:00:00',
        ]);
        $this->assertDatabaseMissing('appointments', [
            'business_id' => $business->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'source_channel' => Appointment::SOURCE_WHATSAPP,
        ]);
        $this->assertDatabaseHas('conversation_states', [
            'business_id' => $business->id,
            'state' => 'completed',
        ]);
        $this->assertTrue($business->conversationMessages()->where('body', 'like', '%Hora: 09:00%')->exists());
    }

    public function test_whatsapp_simulator_understands_flexible_full_booking_message(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'whatsapp_settings' => [
                'enabled' => true,
                'phone' => '573001112233',
                'confirmation_message' => 'Tu cita quedo confirmada.',
                'appointment_status' => 'confirmed',
            ],
        ]);
        $service = $business->services()->create(['name' => 'Fisioterapia', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Laura Mora', 'is_active' => true]);
        $service->professionals()->syncWithPivotValues([$professional->id], ['business_id' => $business->id]);
        $this->openWeekday($business, 1);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('whatsapp-simulator.store'), [
                'phone' => '573001112233',
                'name' => 'Ana WhatsApp',
                'body' => 'Quiero agendar fisioterapia con Laura el 2026/09/07 a las 9',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('appointments', [
            'business_id' => $business->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 09:00:00',
            'source_channel' => Appointment::SOURCE_WHATSAPP,
            'status' => 'confirmed',
        ]);
    }

    public function test_whatsapp_same_conversation_can_create_more_than_one_booking(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'whatsapp_settings' => [
                'enabled' => true,
                'phone' => '573001112233',
                'confirmation_message' => 'Tu cita quedo confirmada.',
                'appointment_status' => 'confirmed',
            ],
        ]);
        $service = $business->services()->create(['name' => 'Fisioterapia', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Laura Mora', 'is_active' => true]);
        $service->professionals()->syncWithPivotValues([$professional->id], ['business_id' => $business->id]);
        $this->openWeekday($business, 1);

        foreach ([
            'Quiero agendar fisioterapia con Laura el 2026-09-07 a las 9',
            'Quiero agendar fisioterapia con Laura el 2026-09-07 a las 10',
        ] as $body) {
            $this->actingAs($user)
                ->withSession(['business_id' => $business->id])
                ->post(route('whatsapp-simulator.store'), [
                    'phone' => '573001112233',
                    'name' => 'Ana WhatsApp',
                    'body' => $body,
                ])
                ->assertRedirect();
        }

        $this->assertSame(2, $business->appointments()->where('source_channel', Appointment::SOURCE_WHATSAPP)->count());
        $this->assertDatabaseHas('appointments', [
            'business_id' => $business->id,
            'starts_at' => '2026-09-07 09:00:00',
            'source_channel' => Appointment::SOURCE_WHATSAPP,
            'status' => Appointment::STATUS_CONFIRMED,
        ]);
        $this->assertDatabaseHas('appointments', [
            'business_id' => $business->id,
            'starts_at' => '2026-09-07 10:00:00',
            'source_channel' => Appointment::SOURCE_WHATSAPP,
            'status' => Appointment::STATUS_CONFIRMED,
        ]);
    }

    public function test_whatsapp_simulator_uses_next_available_slot_after_time_preference(): void
    {
        [$user, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
        ]);
        $service = $business->services()->create(['name' => 'Fisioterapia', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Laura Mora', 'is_active' => true]);
        $service->professionals()->syncWithPivotValues([$professional->id], ['business_id' => $business->id]);
        $this->openWeekday($business, 1);
        $business->appointments()->create([
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 09:00:00',
            'ends_at' => '2026-09-07 10:00:00',
            'status' => 'scheduled',
        ]);

        $this->actingAs($user)
            ->withSession(['business_id' => $business->id])
            ->post(route('whatsapp-simulator.store'), [
                'phone' => '573001112233',
                'name' => 'Ana WhatsApp',
                'body' => 'Quiero una cita de fisioterapia con Laura el 2026-09-07 despues de las 9',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('booking_requests', [
            'business_id' => $business->id,
            'service_id' => $service->id,
            'professional_id' => $professional->id,
            'starts_at' => '2026-09-07 10:00:00',
            'source_channel' => Appointment::SOURCE_WHATSAPP,
            'status' => BookingRequest::STATUS_PENDING,
        ]);
    }

    public function test_meta_whatsapp_webhook_can_be_verified(): void
    {
        config(['services.whatsapp.verify_token' => 'trebbia-test-token']);

        $this->get('/webhooks/meta/whatsapp?hub_mode=subscribe&hub_verify_token=trebbia-test-token&hub_challenge=abc123')
            ->assertOk()
            ->assertSee('abc123');
    }

    public function test_meta_whatsapp_webhook_receives_message_and_sends_reply(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid.outbound-1']],
            ], 200),
        ]);

        [, $business] = $this->tenantUser();
        $business->settings()->firstOrCreate([])->update([
            'slot_interval_minutes' => 30,
            'booking_notice_minutes' => 0,
            'whatsapp_settings' => [
                'enabled' => true,
                'phone' => '573113302090',
                'confirmation_message' => 'Tu cita quedo confirmada.',
                'appointment_status' => 'confirmed',
                'mode' => 'cloud_api',
            ],
        ]);
        $business->whatsappAccounts()->create([
            'display_name' => 'TREBBIA Salud',
            'phone' => '573113302090',
            'phone_number_id' => '1234567890',
            'waba_id' => '9876543210',
            'access_token' => 'EAAB_demo_token',
            'is_active' => true,
            'status' => 'configured',
        ]);
        $service = $business->services()->create(['name' => 'Fisioterapia', 'duration_minutes' => 60, 'price_cents' => 9000000, 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Laura Mora', 'is_active' => true]);
        $service->professionals()->syncWithPivotValues([$professional->id], ['business_id' => $business->id]);
        $this->openWeekday($business, 1);

        $payload = [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '1234567890'],
                        'contacts' => [[
                            'wa_id' => '573001112233',
                            'profile' => ['name' => 'Ana WhatsApp'],
                        ]],
                        'messages' => [[
                            'from' => '573001112233',
                            'id' => 'wamid.inbound-1',
                            'timestamp' => (string) now()->timestamp,
                            'type' => 'text',
                            'text' => ['body' => 'Quiero agendar fisioterapia con Laura el 2026/09/07 a las 9'],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson(route('webhooks.meta.whatsapp.receive'), $payload)
            ->assertOk()
            ->assertSee('EVENT_RECEIVED');

        $this->assertDatabaseHas('appointments', [
            'business_id' => $business->id,
            'starts_at' => '2026-09-07 09:00:00',
            'source_channel' => Appointment::SOURCE_WHATSAPP,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'business_id' => $business->id,
            'external_message_id' => 'wamid.inbound-1',
            'direction' => 'inbound',
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'business_id' => $business->id,
            'direction' => 'outbound',
            'status' => 'sent',
        ]);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/1234567890/messages')
            && $request['to'] === '573001112233'
            && str_contains($request['text']['body'], 'Agregar a mi calendario:')
            && str_contains($request['text']['body'], 'signature='));
    }

    public function test_google_calendar_explains_when_the_api_is_disabled(): void
    {
        config(['services.google_calendar.client_id' => 'fake-id', 'services.google_calendar.client_secret' => 'fake-secret']);
        [$owner, $business] = $this->tenantUser();
        $business->professionals()->create(['name' => 'Perfil propio', 'user_id' => $owner->id, 'is_active' => true]);
        $this->withSession(['business_id' => $business->id]);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['refresh_token' => 'refresh', 'access_token' => 'access', 'expires_in' => 3600]),
            'www.googleapis.com/calendar/v3/calendars' => Http::response([
                'error' => ['details' => [['reason' => 'SERVICE_DISABLED']]],
            ], 403),
        ]);
        $location = $this->post(route('google-calendar.connect'))->assertRedirect()->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $params);
        $this->get(route('google-calendar.callback', ['state' => $params['state'], 'code' => 'fake-code']))
            ->assertRedirect(route('google-calendar.show'))
            ->assertSessionHasErrors(['calendar' => 'Habilita Google Calendar API en el mismo proyecto de Google Cloud donde creaste las credenciales de TREBBIA.']);
        $this->assertDatabaseCount('google_calendar_connections', 0);
    }

    public function test_google_calendar_connects_and_syncs_only_the_professionals_confirmed_appointments(): void
    {
        config(['services.google_calendar.client_id' => 'fake-id', 'services.google_calendar.client_secret' => 'fake-secret']);
        $this->travelTo(CarbonImmutable::parse('2026-09-01 12:00:00', 'UTC'));
        [$owner, $business] = $this->tenantUser();
        $this->openWeekday($business, 1);
        $service = $business->services()->create(['name' => 'Servicio privado', 'duration_minutes' => 60, 'is_active' => true]);
        $client = $business->clients()->create(['name' => 'Paciente reservado', 'is_active' => true]);
        $professional = $business->professionals()->create(['name' => 'Perfil propio', 'user_id' => $owner->id, 'is_active' => true]);
        $other = $business->professionals()->create(['name' => 'Sin conectar', 'is_active' => true]);
        $appointments = app(\App\Services\BookingEngine::class);
        $sync = app(\App\Services\GoogleCalendarSync::class);
        $base = ['client_id' => $client->id, 'service_id' => $service->id, 'professional_id' => $professional->id];
        $confirmed = $appointments->createAppointment($business, $base + [
            'status' => 'confirmed', 'starts_at' => CarbonImmutable::parse('2026-09-07 09:00', 'America/Bogota'),
        ]);
        $appointments->createAppointment($business, $base + [
            'status' => 'scheduled', 'starts_at' => CarbonImmutable::parse('2026-09-07 10:00', 'America/Bogota'),
        ]);
        $this->withSession(['business_id' => $business->id]);
        $this->get(route('google-calendar.show'))->assertOk()->assertSee('Conectar Google Calendar');
        $this->get(route('google-calendar.callback', ['state' => 'incorrecto']))->assertForbidden();

        $remote = [];
        $limited = true;
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$remote, &$limited) {
            if ($request->url() === 'https://oauth2.googleapis.com/token') {
                return Http::response(['refresh_token' => 'refresh-ficticio', 'access_token' => 'access-ficticio', 'expires_in' => 3600]);
            }
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/calendar/v3/calendars') {
                return Http::response(['id' => 'demo-calendar']);
            }
            $id = basename($path);
            if ($limited && $request->method() === 'PATCH') {
                $limited = false;

                return Http::response([], 429, ['Retry-After' => '120']);
            }

            return match ($request->method()) {
                'POST' => Http::response($remote[$request['id']] = $request->data(), 201),
                'PATCH' => isset($remote[$id]) ? Http::response($remote[$id] = $request->data()) : Http::response([], 404),
                'DELETE' => Http::response(tap([], function () use (&$remote, $id): void {
                    unset($remote[$id]);
                }), 204),
            };
        });
        $location = $this->post(route('google-calendar.connect'))->assertRedirect()->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $params);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->get(route('google-calendar.callback', ['state' => $params['state'], 'code' => 'fake-code']))
            ->assertRedirect(route('google-calendar.show'))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('google_calendar_events', 1);
        $connection = \App\Models\GoogleCalendarConnection::firstOrFail();
        $this->assertSame('refresh-ficticio', $connection->refresh_token);
        $this->assertNotSame('refresh-ficticio', $connection->getRawOriginal('refresh_token'));

        $this->assertSame(1, $sync->run());
        $this->assertSame([], $remote);
        $this->assertDatabaseHas('google_calendar_events', ['attempts' => 1, 'last_error' => 'HTTP 429']);
        $this->assertSame(0, $sync->run());
        $this->travel(2)->minutes();
        $this->assertSame(1, $sync->run());
        $this->assertSame(0, $sync->run());
        $id = array_key_first($remote);
        $this->assertSame('2026-09-07T09:00:00-05:00', $remote[$id]['start']['dateTime']);
        $this->assertSame('Cita programada', $remote[$id]['summary']);
        $this->assertStringNotContainsString($client->name, json_encode($remote[$id]));
        $this->assertStringNotContainsString($service->name, json_encode($remote[$id]));
        $this->patch(route('google-calendar.preferences'), ['reminder_minutes' => 30])->assertRedirect();
        $appointments->updateAppointment($confirmed, [
            'starts_at' => CarbonImmutable::parse('2026-09-07 11:00', 'America/Bogota'),
        ]);
        $sync->run();
        $this->assertSame([$id], array_keys($remote));
        $this->assertSame('2026-09-07T11:00:00-05:00', $remote[$id]['start']['dateTime']);
        $this->assertSame(30, $remote[$id]['reminders']['overrides'][0]['minutes']);
        $startsAt = CarbonImmutable::parse('2026-09-07 11:00', 'America/Bogota');
        $appointments->updateAppointment($confirmed, ['professional_id' => $other->id, 'starts_at' => $startsAt]);
        $sync->run();
        $this->assertSame([], $remote);

        $appointments->updateAppointment($confirmed, ['professional_id' => $professional->id, 'starts_at' => $startsAt]);
        $sync->run();
        $this->assertNotSame($id, array_key_first($remote));
        $appointments->archiveAppointment($confirmed);
        $sync->run();
        $this->assertSame([], $remote);
        $this->delete(route('google-calendar.disconnect'))->assertRedirect();
        $this->assertNull($connection->fresh()->refresh_token);
        $this->assertDatabaseCount('google_calendar_events', 0);
    }

    public function test_weekly_breaks_and_preparation_share_the_booking_engine(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'UTC'));
        [$user, $business] = $this->tenantUser();
        $professional = $business->professionals()->create(['name' => 'Profesional', 'is_active' => true, 'user_id' => $user->id]);
        $service = $business->services()->create(['name' => 'Consulta', 'duration_minutes' => 60, 'is_active' => true]);
        $this->openWeekday($business, 1);
        $date = CarbonImmutable::parse('2026-12-28', $business->timezone);
        $booking = app(\App\Services\BookingEngine::class);
        $this->withSession(['business_id' => $business->id]);
        $this->get(route('work-breaks.index'))->assertOk()->assertSee('Agregar descanso semanal');
        $this->post(route('work-breaks.store'), [
            'professional_id' => $professional->id, 'weekdays' => [1], 'starts_at' => '12:00',
            'ends_at' => '14:00', 'label' => 'Almuerzo privado', 'is_active' => 1,
        ])->assertRedirect(route('work-breaks.index'));
        $slots = fn () => $booking->availableSlots($business, $service, $professional->id, $date)->map->format('H:i')->all();
        $this->assertContains('11:00', $slots());
        $this->assertNotContains('11:30', $slots());
        $this->assertContains('14:00', $slots());
        $service->update(['preparation_after' => 10]);
        $this->assertNotContains('11:00', $slots());
        $appointment = $booking->createAppointment($business, [
            'service_id' => $service->id, 'professional_id' => $professional->id,
            'starts_at' => $date->setTime(9, 0), 'status' => 'confirmed',
        ]);
        $this->assertSame('10:00', $appointment->localEnd($business->timezone)->format('H:i'));
        $this->assertSame('2026-12-28 10:10:00', $appointment->occupied_until);
        $this->assertNotContains('10:00', $slots());
        $this->get(route('work-calendar.index', ['date' => '2026-12-28', 'service_id' => $service->id]))
            ->assertOk()->assertSee('Almuerzo privado')->assertSee('Confirmada')->assertSee('14:00');
        $conflict = [
            'professional_id' => $professional->id, 'weekdays' => [1], 'starts_at' => '09:30',
            'ends_at' => '10:10', 'label' => 'Descanso', 'is_active' => 1,
        ];
        $this->post(route('work-breaks.store'), $conflict)->assertSessionHas('work_break_preview');
        $this->assertDatabaseCount('work_breaks', 1);
        $stamp = session('work_break_preview.stamp');
        $this->get(route('work-breaks.index'))->assertOk()->assertSee('Confirmar y conservar las citas');
        $this->post(route('work-breaks.store'), array_replace($conflict, [
            'professional_id' => (string) $professional->id, 'weekdays' => ['1'], 'is_active' => '1', 'confirm' => $stamp,
        ]))->assertRedirect(route('work-breaks.index'));
        $this->assertDatabaseCount('work_breaks', 2);
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => 'confirmed']);
    }

    public function test_professional_calendar_disallows_editing_another_professionals_schedule(): void
    {
        [, $business] = $this->tenantUser();
        $user = User::factory()->create();
        $business->businessUsers()->create(['user_id' => $user->id, 'role' => 'professional', 'is_active' => true]);
        $own = $business->professionals()->create(['name' => 'Perfil propio', 'user_id' => $user->id, 'is_active' => true]);
        $other = $business->professionals()->create(['name' => 'Otro profesional', 'is_active' => true]);
        $schedule = array_fill(1, 7, ['mode' => 'inherit']);
        $schedule[1] = ['mode' => 'open', 'starts_at' => '09:00', 'ends_at' => '17:00'];
        $this->actingAs($user)->withSession(['business_id' => $business->id]);
        $this->put(route('work-breaks.schedule', $own), ['schedule' => $schedule])->assertRedirect(route('work-breaks.index'));
        $this->assertDatabaseHas('professional_schedules', ['professional_id' => $own->id, 'weekday' => 1, 'starts_at' => '09:00']);
        $this->put(route('work-breaks.schedule', $other), ['schedule' => $schedule])->assertNotFound();
        $payload = ['scope' => 'professional', 'professional_id' => $own->id, 'mode' => 'single', 'date' => '2026-12-28',
            'all_day' => 1, 'reason' => 'Vacaciones', 'confirm_impact' => 1];
        $this->post(route('blocked-times.store'), array_replace($payload, ['professional_id' => $other->id]))->assertForbidden();
        $this->post(route('blocked-times.store'), $payload)->assertRedirect();
        $this->assertDatabaseHas('blocked_times', ['professional_id' => $own->id, 'starts_at' => '2026-12-28 00:00:00',
            'ends_at' => '2026-12-29 00:00:00']);
    }

    private function tenantUser(string $businessName = 'Clinica Demo', string $email = 'owner@example.com'): array
    {
        $user = User::factory()->create(['email' => $email]);

        $this->actingAs($user)->post(route('business.store'), [
            'name' => $businessName,
            'industry' => 'Servicios profesionales',
            'timezone' => 'America/Bogota',
        ]);

        return [$user, Business::where('name', $businessName)->firstOrFail()];
    }

    private function openWeekday(Business $business, int $weekday): void
    {
        BusinessSchedule::updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => null, 'weekday' => $weekday],
            ['opens_at' => '08:00', 'closes_at' => '18:00', 'is_closed' => false],
        );
    }
}
