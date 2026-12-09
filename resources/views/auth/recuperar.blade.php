@extends('layouts.app', ['page' => 'resources/js/pages/recuperar.js'])
@section('title', 'Recuperar acceso')

@section('content')
<section class="card wide" id="recuperar">
    <script type="application/json" id="config">@json($config)</script>

    {{-- Paso 1: segundo factor --}}
    <form data-step="verify" novalidate>
        <h1>Recuperar acceso</h1>
        <p class="muted">Primero confirma que eres tú con el código de Google Authenticator.</p>
        <label class="field">
            <span>Código de verificación</span>
            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required autofocus>
        </label>
        <button class="btn" type="submit">Verificar</button>
    </form>

    {{-- Paso 2: clave de recuperación + contraseña nueva --}}
    <form data-step="reset" hidden novalidate>
        <h1>Nueva contraseña maestra</h1>
        <label class="field">
            <span>Clave de recuperación</span>
            <input type="text" name="recovery_key" autocomplete="off" spellcheck="false" placeholder="XXXX-XXXX-XXXX-XXXX-XXXX-XXXX-XXXX-XXXX" required>
        </label>
        <label class="field">
            <span>Nueva contraseña maestra</span>
            <input type="password" name="password" autocomplete="new-password" minlength="12" required>
        </label>
        <label class="field">
            <span>Repite la contraseña</span>
            <input type="password" name="password_confirmation" autocomplete="new-password" required>
        </label>
        <ul class="problems" hidden></ul>
        <button class="btn" type="submit">Recuperar mis datos</button>
    </form>

    {{-- Paso 3: nueva clave de recuperación --}}
    <div data-step="new_recovery" hidden>
        <h1>Tu nueva clave de recuperación</h1>
        <p class="muted">La anterior dejó de funcionar. <strong>Guárdala ahora</strong>; no se volverá a mostrar.</p>
        <output class="recovery-key" data-recovery-key></output>
        <div class="row">
            <button class="btn secondary" type="button" data-action="copy">Copiar</button>
            <button class="btn secondary" type="button" data-action="download">Descargar .txt</button>
        </div>
        <label class="check"><input type="checkbox" data-saved><span>Guardé la nueva clave en un lugar seguro.</span></label>
        <button class="btn" type="button" data-action="finish" disabled>Guardar y terminar</button>
    </div>

    <div data-step="help" hidden>
        <h1>Solicitud enviada</h1>
        <p class="muted" data-help-message></p>
    </div>

    <p class="status" role="status" aria-live="polite"></p>
    <p class="alt" data-help-link hidden><button type="button" class="link" data-action="help">No tengo mi clave de recuperación</button></p>
</section>
@endsection
