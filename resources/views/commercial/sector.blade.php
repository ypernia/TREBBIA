@extends('commercial.layout')
@section('title', $content['title'].' | TREBBIA')
@section('description', $content['description'])
@section('canonical', route('commercial.sector', $sector))
@section('content')
<section class="hero wrap sector-hero">
    <div class="hero-copy">
        <h1>{{ $content['title'] }}</h1>
        <p class="lead">{{ $content['description'] }}</p>
        <div class="actions">
            @include('commercial.start')
            <a class="button ghost" href="{{ route('home') }}#demo">Explorar demo</a>
        </div>
    </div>
    <figure class="preview">
        <div class="window"><span>Agenda semanal</span><a href="{{ asset('marketing/site/agenda.webp') }}">Ampliar captura</a></div>
        <img src="{{ asset('marketing/site/agenda.webp') }}" width="1260" height="709" alt="Agenda semanal de TREBBIA con datos ficticios">
    </figure>
</section>
<section class="product"><div class="wrap">
    <h2>Cómo usar TREBBIA en tu negocio</h2>
    <div class="cards">
        @foreach ($content['sections'] as $title => $description)
            <article><h3>{{ $title }}</h3><p>{{ $description }}</p></article>
        @endforeach
    </div>
</div></section>
<section class="wrap section commercial-end">
    <h2>Encuentra el plan para tu equipo</h2>
    <div class="actions"><a class="button" href="{{ route('home') }}#planes">Comparar planes</a></div>
</section>
@endsection
