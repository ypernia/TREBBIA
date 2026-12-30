@extends('commercial.layout')
@section('title', 'TREBBIA | Agenda y gestión para negocios de servicios')
@section('description', 'Recibe reservas en línea y organiza citas, horarios, clientes y profesionales desde una sola agenda. Explora TREBBIA sin registro.')
@section('content')
<section class="hero wrap">
<div class="hero-copy"><p class="kicker">Gestión para negocios de servicios</p>
<h1>Gestiona tu negocio desde tu agenda.</h1>
<p class="lead">Recibe reservas, organiza horarios y coordina clientes, servicios y equipo desde un solo lugar.</p>
<div class="actions">
    @include('commercial.start')
    <a class="button ghost" href="#demo">Explorar demo sin registro</a>
</div>
</div>
<figure class="preview"><div class="window"><span>Agenda semanal</span><a href="{{ asset('marketing/site') }}/agenda.webp">Ampliar captura</a></div><img src="{{ asset('marketing/site') }}/agenda.webp" width="1260" height="709" alt="Captura de la agenda semanal de TREBBIA con una cita de demostración ficticia de Vital Motion"></figure>
</section>
<span id="plataforma"></span><span id="beneficios"></span><span id="capacidades"></span>
<section id="producto" class="product"><div class="wrap">
<h2>De la reserva a la atención</h2>
<div class="cards">
<article><h3>Recibe reservas</h3><p>Comparte tu enlace por WhatsApp, redes o QR. El cliente puede elegir servicio, profesional y horario disponible.</p></article>
<article><h3>Coordina el día</h3><p>Organiza horarios, descansos y bloqueos. Revisa solicitudes, confirma citas o propone otra hora.</p></article>
<article><h3>Consulta el historial</h3><p>Revisa las citas, los datos de contacto y la actividad de tus servicios y profesionales.</p></article>
</div></div></section>
<span id="funciona"></span><span id="canales"></span>
<section id="demo" class="wrap section">
<div class="section-head"><div><p class="kicker">Recorrido sin registro</p><h2>Explora TREBBIA</h2></div><p>Capturas del producto con datos ficticios. Recorre la reserva, la agenda y el historial del negocio.</p></div>
<div class="demo-layout">
<nav aria-label="Vistas de la demostración" class="demo-steps">
<button type="button" data-shot="reservas" aria-pressed="true"><strong>1. Reservar</strong><span>El cliente elige cuándo venir.</span></button>
<button type="button" data-shot="agenda" aria-pressed="false"><strong>2. Ver la agenda</strong><span>El negocio consulta las citas confirmadas.</span></button>
<button type="button" data-shot="jornada" aria-pressed="false"><strong>3. Consultar la jornada</strong><span>El equipo revisa su disponibilidad.</span></button>
<button type="button" data-shot="clientes" aria-pressed="false"><strong>4. Ver clientes</strong><span>El negocio accede al historial de citas.</span></button>
</nav>
<figure class="preview demo-window"><div class="window"><span id="shot-title" aria-live="polite">Portal de reservas</span><a id="shot-link" href="{{ asset('marketing/site') }}/reservas.webp">Ampliar captura</a></div><img id="shot" src="{{ asset('marketing/site') }}/reservas.webp" width="1260" height="709" alt="Portal público de reservas con servicio, profesional y horarios"></figure>
</div>
</section>
<section id="sectores" class="product"><div class="wrap">
<h2>TREBBIA para tu tipo de negocio</h2>
<div class="cards sectors">
<article><h3><a class="text-link" href="{{ route('commercial.sector', 'fisioterapia') }}">Fisioterapia</a></h3><p>Organiza valoraciones, citas de seguimiento y expedientes con acceso profesional autorizado.</p></article>
<article><h3>Consultorios</h3><p>Coordina consultas, profesionales y espacios. La historia clínica se habilita según actividad y acceso.</p></article>
<article><h3><a class="text-link" href="{{ route('commercial.sector', 'barberias') }}">Barberías</a></h3><p>Publica servicios y deja que el cliente elija cuándo atenderse y con quién.</p></article>
<article><h3>Belleza y spa</h3><p>Gestiona distintas duraciones, tiempos de preparación y jornadas del equipo.</p></article>
</div></div></section>
<section id="planes" class="wrap section">
<div class="section-head"><div><p class="kicker">Planes para cada etapa</p><h2>Encuentra tu plan</h2></div><p>{{ config('trebbia.trial.days') }} días para probar TREBBIA. Precios de catálogo en pesos colombianos.</p></div>
@include('commercial.plans')
</section>
<section id="preguntas" class="product"><div class="wrap faq">
<h2>Preguntas frecuentes</h2>
<details><summary>¿Mis clientes necesitan crear una cuenta para reservar?</summary><p>Pueden usar el enlace público cuando el negocio lo habilita. El negocio decide si las solicitudes requieren confirmación manual.</p></details>
<details><summary>¿Cómo funciona WhatsApp?</summary><p>Puedes compartir el enlace de reservas y contactar clientes. La conversación automatizada requiere un plan compatible y activación con Meta.</p></details>
<details><summary>¿Quién puede consultar la historia clínica?</summary><p>Los profesionales autorizados para ese expediente. Aplica a negocios elegibles y la nota clínica queda dentro de TREBBIA.</p></details>
</div></section>
<section id="confianza" class="wrap section">
    <p class="kicker">Confianza</p>
    <h2>Tu información y la de tus clientes se maneja con reserva</h2>
    <p class="lead">Tu equipo accede según su rol. Los expedientes clínicos se consultan desde perfiles profesionales autorizados.</p>
    <a class="text-link" href="{{ route('legal.privacy') }}">Consultar la política de privacidad</a>
</section>
<section class="wrap section commercial-end">
    <h2>Empieza con tu primera reserva</h2>
    <div class="actions">@include('commercial.start') <a class="button ghost" href="#demo">Ver el recorrido</a></div>
</section>
@endsection
