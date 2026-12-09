@extends('layouts.app')
@section('title', 'Recuperar acceso')

@section('content')
<section class="card">
    <h1>Recuperar acceso</h1>
    <p class="muted">Te enviaremos un enlace por correo. Para recuperar tus datos necesitarás también tu clave de recuperación y Google Authenticator.</p>
    <form method="POST" action="{{ route('recuperar.send') }}">
        @csrf
        <label class="field">
            <span>Correo</span>
            <input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus>
            @error('email') <small class="error">{{ $message }}</small> @enderror
        </label>
        <button class="btn" type="submit">Enviar enlace</button>
    </form>
    <p class="alt"><a href="{{ route('login') }}">Volver a ingresar</a></p>
</section>
@endsection
