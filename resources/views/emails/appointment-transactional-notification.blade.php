@php
    $isBusinessRecipient = $recipientType === 'business';
    $startsAt = $reservation->localStart($business->timezone);
    $endsAt = $reservation->localEnd($business->timezone);
    $proposal = $reservation instanceof \App\Models\BookingRequest
        ? ($reservation->source_metadata['alternative_proposal'] ?? null)
        : null;
    $proposedStartsAt = $proposal
        ? \Carbon\CarbonImmutable::parse($proposal['proposed_starts_at'])->setTimezone($business->timezone)
        : null;
    $proposedEndsAt = $proposal && $reservation->service
        ? \App\Support\BookingTime::finish($proposedStartsAt, $reservation->service->duration_minutes)
        : null;
    $clientName = $reservation->client?->name ?? 'Cliente';
    $serviceName = $reservation->service?->name ?? 'Servicio';
    $professionalName = $reservation->professional?->name ?? 'Profesional';

    $headline = match ($event) {
        'booking_requested' => 'Nueva solicitud de reserva',
        'public_appointment_confirmed' => 'Nueva cita confirmada',
        'appointment_confirmed' => 'Tu cita fue confirmada',
        'booking_alternative_proposed' => 'Tenemos una nueva opcion para tu cita',
        'booking_alternative_accepted' => $isBusinessRecipient ? 'El cliente aceptó el nuevo horario' : 'Tu cita fue confirmada',
        'booking_alternative_rejected' => $isBusinessRecipient ? 'El cliente rechazó el horario propuesto' : 'Registramos tu respuesta',
        'booking_rejected' => 'Tu solicitud no fue aprobada',
        'appointment_cancelled' => 'Tu cita fue cancelada',
        'appointment_rescheduled' => 'Tu cita fue reprogramada',
        default => 'Actualizacion de reserva',
    };

    $intro = match ($event) {
        'booking_requested' => 'Un cliente acaba de solicitar una cita y necesita revision del negocio.',
        'public_appointment_confirmed' => 'Un cliente acaba de reservar una cita y quedo confirmada automaticamente.',
        'appointment_confirmed' => "Hola {$clientName}, {$business->name} confirmo tu cita.",
        'booking_alternative_proposed' => "Hola {$clientName}, el horario solicitado ya no esta disponible. {$business->name} te propone una nueva opcion.",
        'booking_alternative_accepted' => $isBusinessRecipient
            ? "{$clientName} aceptó el nuevo horario. La cita quedó confirmada en la agenda."
            : "Hola {$clientName}, tu cita con {$business->name} quedó confirmada en el nuevo horario.",
        'booking_alternative_rejected' => $isBusinessRecipient
            ? "{$clientName} indicó que no puede asistir en el horario propuesto. No se creó una cita."
            : "Hola {$clientName}, registramos que no puedes asistir en el horario propuesto por {$business->name}. No se creó una cita.",
        'booking_rejected' => "Hola {$clientName}, {$business->name} reviso tu solicitud y no pudo aprobarla.",
        'appointment_cancelled' => "Hola {$clientName}, {$business->name} cancelo tu cita.",
        'appointment_rescheduled' => "Hola {$clientName}, {$business->name} reprogramo tu cita.",
        default => 'Hay una actualizacion relacionada con tu reserva.',
    };

    $actionUrl = $isBusinessRecipient
        ? route('dashboard')
        : route('public-booking.show', $business->slug);
    $actionText = $isBusinessRecipient ? 'Revisar en TREBBIA' : 'Crear nueva reserva';
    $calendarUrl = ! $isBusinessRecipient && $reservation instanceof \App\Models\Appointment
        && \App\Support\AppointmentCalendar::canExport($reservation)
        && in_array($event, ['appointment_confirmed', 'public_appointment_confirmed', 'booking_alternative_accepted', 'appointment_rescheduled'], true)
        ? \App\Support\AppointmentCalendar::link($business, $reservation)
        : null;
@endphp

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $headline }}</title>
</head>
<body style="margin:0;background:#f6f7f4;color:#18211f;font-family:Arial,sans-serif;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f6f7f4;padding:24px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:620px;background:#ffffff;border:1px solid #e1e6e0;border-radius:12px;padding:28px;">
                    <tr>
                        <td>
                            <p style="margin:0 0 8px;color:#245f57;font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:1px;">TREBBIA</p>
                            <h1 style="margin:0;color:#0f172a;font-size:24px;line-height:1.25;">{{ $headline }}</h1>
                            <p style="margin:12px 0 0;color:#64748b;font-size:15px;line-height:1.6;">{{ $intro }}</p>

                            @if ($event === 'appointment_rescheduled' && $previousSchedule)
                                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin-top:20px;border:1px solid #e8ddd0;border-radius:10px;background:#fffaf3;">
                                    <tr>
                                        <td style="padding:16px;font-size:14px;line-height:1.7;color:#4b5563;">
                                            <strong>Horario anterior:</strong><br>
                                            {{ $previousSchedule['starts_at']->timezone($business->timezone)->format('d/m/Y H:i') }}
                                            -
                                            {{ $previousSchedule['ends_at']->timezone($business->timezone)->format('H:i') }}
                                        </td>
                                    </tr>
                                </table>
                            @endif

                            @if ($event === 'booking_alternative_proposed' && $proposedStartsAt)
                                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin-top:20px;border:1px solid #b9dfd5;border-radius:10px;background:#edf8f5;">
                                    <tr>
                                        <td style="padding:16px;font-size:14px;line-height:1.7;color:#245f57;">
                                            <strong>Horario propuesto:</strong><br>
                                            {{ $proposedStartsAt->format('d/m/Y H:i') }}
                                            @if ($proposedEndsAt)
                                                - {{ $proposedEndsAt->format('H:i') }}
                                            @endif
                                        </td>
                                    </tr>
                                </table>
                            @endif

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin-top:24px;border:1px solid #e1e6e0;border-radius:10px;background:#f8faf8;">
                                <tr>
                                    <td style="padding:18px;font-size:14px;line-height:1.8;color:#334155;">
                                        <strong>Negocio:</strong> {{ $business->name }}<br>
                                        <strong>Cliente:</strong> {{ $clientName }}<br>
                                        <strong>Servicio:</strong> {{ $serviceName }}<br>
                                        <strong>Profesional:</strong> {{ $professionalName }}<br>
                                        @if ($event === 'booking_alternative_rejected' && $proposedStartsAt)
                                            <strong>Horario propuesto:</strong> {{ $proposedStartsAt->format('d/m/Y H:i') }}<br>
                                        @elseif ($event === 'booking_alternative_proposed')
                                            <strong>Horario solicitado:</strong> {{ $startsAt->format('d/m/Y H:i') }} - {{ $endsAt->format('H:i') }}<br>
                                        @else
                                            <strong>Fecha:</strong> {{ $startsAt->format('d/m/Y') }}<br>
                                            <strong>Hora:</strong> {{ $startsAt->format('H:i') }} - {{ $startsAt->isSameDay($endsAt) ? $endsAt->format('H:i') : $endsAt->format('d/m/Y H:i') }}<br>
                                        @endif
                                        <strong>Estado:</strong>
                                        @switch($event)
                                            @case('booking_requested') Pendiente de aprobacion @break
                                            @case('public_appointment_confirmed') Confirmada @break
                                            @case('appointment_confirmed')
                                            @case('booking_alternative_accepted') Confirmada @break
                                            @case('booking_alternative_rejected') Horario rechazado por el cliente @break
                                            @case('booking_alternative_proposed') Esperando tu respuesta @break
                                            @case('booking_rejected') No aprobada @break
                                            @case('appointment_cancelled') Cancelada @break
                                            @case('appointment_rescheduled') Reprogramada @break
                                            @default Actualizada
                                        @endswitch
                                        @if ($reservation->notes && ! in_array($event, ['booking_alternative_accepted', 'booking_alternative_rejected'], true))
                                            <br><strong>Notas:</strong> {{ $reservation->notes }}
                                        @endif
                                    </td>
                                </tr>
                            </table>

                            <p style="margin:24px 0 0;">
                                @if ($event === 'booking_alternative_proposed' && $actions)
                                    <a href="{{ $actions['confirm_url'] }}" style="display:inline-block;background:#24695f;color:#ffffff;text-decoration:none;font-weight:700;padding:13px 18px;border-radius:8px;">Confirmar nuevo horario</a>
                                    <a href="{{ $actions['reject_url'] }}" style="display:inline-block;margin-left:8px;background:#eef2ef;color:#245f57;text-decoration:none;font-weight:700;padding:13px 18px;border-radius:8px;">No puedo asistir</a>
                                @elseif ($calendarUrl)
                                    <a href="{{ $calendarUrl }}" style="display:inline-block;background:#24695f;color:#ffffff;text-decoration:none;font-weight:700;padding:13px 18px;border-radius:8px;">Agregar a mi calendario</a>
                                @else
                                    <a href="{{ $actionUrl }}" style="display:inline-block;background:#24695f;color:#ffffff;text-decoration:none;font-weight:700;padding:13px 18px;border-radius:8px;">{{ $actionText }}</a>
                                @endif
                            </p>

                            @if (in_array($event, ['appointment_rescheduled', 'appointment_cancelled'], true) && ! $isBusinessRecipient)
                                <p style="color:#64748b;font-size:13px;">Si ya guardaste esta cita en un calendario, {{ $event === 'appointment_cancelled' ? 'retira el evento' : 'actualiza el horario' }}.</p>
                            @endif

                            <p style="margin:24px 0 0;color:#64748b;font-size:13px;line-height:1.6;">
                                Este correo fue enviado automaticamente desde Notificaciones TREBBIA.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
