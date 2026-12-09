<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Contacto · {{ config('empresa.nombre') }}</title>
    @vite(['resources/css/app.css', 'resources/js/pages/formulario.js'])
    <link rel="stylesheet" href="{{ route('marca.css') }}">
</head>
<body class="embed">
<main id="buzon">
    <script type="application/json" id="config">@json($config)</script>

    <form class="embed-form" data-form novalidate @if (! $config['disponible']) hidden @endif>
        <div class="embed-grid">
            <label class="field"><span>Nombre y apellido *</span><input type="text" name="nombre" maxlength="120" autocomplete="name" required></label>
            <label class="field"><span>Institución *</span><input type="text" name="institucion" maxlength="160" autocomplete="organization" required></label>
            <label class="field"><span>Cargo</span><input type="text" name="cargo" maxlength="120" autocomplete="organization-title"></label>
            <label class="field"><span>País *</span><select name="pais" required><option value="">Elegir…</option></select></label>
            <label class="field"><span>Correo</span><input type="email" name="correo" maxlength="160" autocomplete="email" inputmode="email"></label>
            <label class="field"><span>WhatsApp</span><input type="tel" name="whatsapp" maxlength="30" autocomplete="tel" inputmode="tel" placeholder="+56 9 1234 5678"></label>
            <label class="field" data-interes-field><span>Interés</span><input type="text" name="interes" maxlength="200"></label>
            <label class="field"><span>¿Cómo prefieres que te contactemos? *</span>
                <select name="canal" required>
                    <option value="correo">Por correo</option>
                    <option value="whatsapp">Por WhatsApp</option>
                    <option value="telefono">Por llamada telefónica</option>
                </select>
            </label>
            <label class="field full"><span>Mensaje</span><textarea name="mensaje" rows="4" maxlength="3000"></textarea></label>
        </div>
        {{-- campo trampa para robots: oculto para las personas y los lectores de pantalla --}}
        <label class="hp" aria-hidden="true">Sitio web <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
        <label class="check consent">
            <input type="checkbox" name="consentimiento" required>
            <span>Acepto la <a data-policy-link target="_blank" rel="noopener">política de privacidad</a> y que {{ config('empresa.nombre') }} me contacte por el medio que elegí para responder mi consulta. *</span>
        </label>
        <div class="row">
            <button class="btn" type="submit">Enviar</button>
            <p class="status" role="status" aria-live="polite"></p>
        </div>
        <p class="muted small">Tus datos viajan cifrados y solo los lee el equipo comercial.</p>
    </form>

    <div class="embed-done" data-done hidden tabindex="-1">
        <h2>¡Gracias! Recibimos tu mensaje.</h2>
        <p>Te contactaremos pronto por el medio que elegiste.</p>
    </div>

    <p class="embed-done" data-unavailable @if ($config['disponible']) hidden @endif>
        El formulario no está disponible en este momento. Escríbenos por los otros canales del sitio.
    </p>
</main>
</body>
</html>
