<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title')</title>
    <meta name="description" content="@yield('description')">
    <link rel="canonical" href="@yield('canonical', route('home'))">
    <meta property="og:type" content="website">
    <meta property="og:title" content="@yield('title')">
    <meta property="og:description" content="@yield('description')">
    <meta property="og:url" content="@yield('canonical', route('home'))">
    <meta property="og:image" content="{{ asset('marketing/site/agenda.webp') }}">
    <link rel="stylesheet" href="{{ asset('marketing/site/site.css') }}">
    <script src="{{ asset('marketing/site/demo.js') }}" defer></script>
</head>
<body>
<a class="skip" href="#contenido">Ir al contenido</a>
<header><div class="wrap nav">
    <a class="brand" href="{{ route('home') }}"><img src="{{ asset('marketing/site/marca.svg') }}" width="44" height="44" alt=""> TREBBIA</a>
    <nav aria-label="Navegación principal">
        <a href="{{ route('home') }}#producto">Producto</a>
        <a href="{{ route('home') }}#sectores">Sectores</a>
        <a href="{{ route('home') }}#planes">Planes</a>
        <a href="{{ route('home') }}#preguntas">Preguntas</a>
    </nav>
    @auth
        <a class="button small" href="{{ route('home') }}">Mi cuenta</a>
    @else
        <a class="button small" href="{{ route('login') }}">Entrar</a>
    @endauth
</div></header>
<main id="contenido">
    @yield('content')
</main>
<footer><div class="wrap foot">
    <strong>TREBBIA es desarrollada por GEINAPPS.</strong>
    <nav aria-label="Información legal">
        <a href="{{ route('legal.privacy') }}">Privacidad</a>
        <a href="{{ route('legal.data') }}">Tratamiento de datos</a>
        <a href="{{ route('legal.terms') }}">Términos</a>
        <a href="mailto:soporte@trebbia.app">Soporte</a>
    </nav>
</div></footer>
</body>
</html>
