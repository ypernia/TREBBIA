@php($plans = config('trebbia.plans'))
<div class="cards plans">
@foreach ($plans as $plan)
    <article>
        <h3>{{ str_replace('TREBBIA ', '', $plan['name']) }}</h3>
        <strong>${{ number_format($plan['monthly_price_cents'] / 100, 0, ',', '.') }} <small>al mes</small></strong>
        <p>${{ number_format($plan['annual_price_cents'] / 100, 0, ',', '.') }} al año</p>
        <ul class="plan-list">
            @foreach (['monthly_appointments' => 'citas al mes', 'professionals' => 'profesionales', 'branches' => 'sedes'] as $key => $label)
                <li>{{ $plan['limits'][$key] ?? 'Sin tope configurado de' }} {{ $label }}</li>
            @endforeach
        </ul>
    </article>
@endforeach
</div>
<details class="compare">
    <summary>Ver la comparación completa</summary>
    <div class="compare-panels">
        @foreach ($plans as $plan)
            <section>
                <h3>{{ $plan['name'] }}</h3>
                <dl>
                    @foreach (['services' => 'Servicios', 'users' => 'Usuarios', 'resources' => 'Recursos'] as $key => $label)
                        <div><dt>{{ $label }}</dt><dd>{{ $plan['limits'][$key] ?? 'Sin tope configurado' }}</dd></div>
                    @endforeach
                    <div><dt>Agenda, clientes y reservas públicas</dt><dd>Incluido</dd></div>
                    <div><dt>Enlace para WhatsApp</dt><dd>Incluido</dd></div>
                    <div><dt>Historia clínica</dt><dd>Para negocios y profesionales elegibles</dd></div>
                    <div><dt>Plantillas y gestión de recordatorios</dt><dd>{{ $plan['entitlements']['automation.enabled'] ? 'Incluido' : '—' }}</dd></div>
                    <div><dt>WhatsApp automático</dt><dd>{{ $plan['entitlements']['whatsapp_auto.enabled'] ? 'Requiere activación' : '—' }}</dd></div>
                </dl>
            </section>
        @endforeach
    </div>
</details>
