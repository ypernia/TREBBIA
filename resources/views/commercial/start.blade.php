@auth
    <a class="button" href="{{ route('home') }}">Ir a mi cuenta</a>
@else
    <a class="button" href="{{ route('register') }}">Empezar prueba de {{ config('trebbia.trial.days') }} días</a>
@endauth
