@extends('layouts.app', ['page' => 'resources/js/pages/activar.js'])
@section('title', 'Activar cuenta')

@section('content')
<section class="card wide" id="activar">
    <script type="application/json" id="config">@json($config)</script>

    <ol class="steps" aria-label="Pasos">
        <li data-for="password" class="current">Contraseña maestra</li>
        <li data-for="recovery">Clave de recuperación</li>
        <li data-for="two_factor">Google Authenticator</li>
    </ol>

    {{-- Paso 1 --}}
    <form data-step="password" novalidate>
        <h1>Hola, {{ $user->name }}</h1>
        <p class="muted">Define tu <strong>contraseña maestra</strong>. Con ella se cifran tus datos en este navegador: nadie más la conoce, ni el administrador, y no se envía al servidor.</p>
        <label class="field">
            <span>Contraseña maestra</span>
            <input type="password" name="password" autocomplete="new-password" minlength="12" required autofocus>
            <small>Mínimo 12 caracteres. Una frase larga es más segura y fácil de recordar.</small>
        </label>
        <label class="field">
            <span>Repite la contraseña</span>
            <input type="password" name="password_confirmation" autocomplete="new-password" required>
        </label>
        <ul class="problems" hidden></ul>

        <label class="check">
            <input type="checkbox" name="acepta_politica" required>
            <span>He leído y acepto la <a href="{{ route('privacidad') }}" target="_blank" rel="noopener">política de tratamiento de datos personales</a> (versión {{ config('empresa.politica_version') }}).</span>
        </label>
        <label class="check">
            <input type="checkbox" name="acepta_info_recuperacion" required>
            <span>Fui informado/a de que, si pierdo mi contraseña maestra y mi clave de recuperación, el administrador de {{ config('empresa.nombre') }} puede restaurar mi acceso tras verificar mi identidad, y que esa operación queda registrada.</span>
        </label>
        <button class="btn" type="submit">Crear mis llaves</button>
    </form>

    {{-- Paso 2 --}}
    <div data-step="recovery" hidden>
        <h1>Tu clave de recuperación</h1>
        <p class="muted">Si olvidas tu contraseña maestra, esta clave te permite recuperar tus datos. <strong>Solo se muestra ahora.</strong> Guárdala impresa o en un lugar seguro fuera de este computador.</p>
        <output class="recovery-key" data-recovery-key></output>
        <div class="row">
            <button class="btn secondary" type="button" data-action="copy">Copiar</button>
            <button class="btn secondary" type="button" data-action="download">Descargar .txt</button>
        </div>
        <label class="check">
            <input type="checkbox" data-saved>
            <span>Guardé mi clave de recuperación en un lugar seguro.</span>
        </label>
        <button class="btn" type="button" data-action="continue" disabled>Continuar</button>
    </div>

    {{-- Paso 3 --}}
    <form data-step="two_factor" hidden novalidate>
        <h1>Verificación en dos pasos</h1>
        <p class="muted">Escanea el código con Google Authenticator (o Microsoft Authenticator, Authy) e ingresa el código de 6 dígitos que aparece.</p>
        <div class="qr"><img alt="Código QR para Google Authenticator" data-qr width="220" height="220"></div>
        <details>
            <summary>¿No puedes escanear? Ingresa esta clave manualmente</summary>
            <code data-secret></code>
        </details>
        <label class="field">
            <span>Código de verificación</span>
            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required>
        </label>
        <button class="btn" type="submit">Activar cuenta</button>
    </form>

    <p class="status" role="status" aria-live="polite"></p>
</section>
@endsection
