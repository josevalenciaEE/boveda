@extends('layouts.app', ['page' => 'resources/js/pages/login.js'])
@section('title', 'Ingresar')

@section('content')
<section class="card" id="login">
    @if (request('cuenta') === 'eliminada')
        <p class="flash ok" role="status">Tu cuenta fue eliminada. Te enviamos un correo de confirmación.</p>
    @endif
    <h1>Ingresar a la bóveda</h1>

    <form data-step="password" novalidate>
        <label class="field">
            <span>Correo</span>
            <input type="email" name="email" autocomplete="username" required autofocus>
        </label>
        <label class="field">
            <span>Contraseña maestra</span>
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button class="btn" type="submit">Continuar</button>
    </form>

    <form data-step="two_factor" hidden novalidate>
        <p class="muted">Abre Google Authenticator e ingresa el código de 6 dígitos de <strong>{{ config('empresa.nombre') }}</strong>.</p>
        <label class="field">
            <span>Código de verificación</span>
            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="7" required>
        </label>
        <button class="btn" type="submit">Ingresar</button>
    </form>

    <p class="status" role="status" aria-live="polite"></p>
    <p class="alt"><a href="{{ route('recuperar') }}">Olvidé mi contraseña maestra</a></p>
</section>
@endsection
