<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Correos de {{ config('empresa.nombre') }}</title>
    @vite(['resources/css/app.css'])
    <link rel="stylesheet" href="{{ route('marca.css') }}">
</head>
<body class="doc">
<main class="baja">
    <div class="card narrow stack">
        @if ($hecho)
            <h1>Listo, te diste de baja</h1>
            <p>No volverás a recibir correos de seguimiento de {{ config('empresa.nombre') }} en esta dirección.</p>
            <p class="muted small">Si fue un error o quieres volver a recibirlos, responde cualquiera de nuestros correos o escríbenos a
                <a href="mailto:{{ config('empresa.email_datos') }}">{{ config('empresa.email_datos') }}</a>.</p>
        @else
            <h1>¿Dejar de recibir nuestros correos?</h1>
            <p>Confirma y no te enviaremos más correos de seguimiento de {{ config('empresa.nombre') }} a esta dirección.</p>
            <form method="post" action="{{ $accion }}">
                <button class="btn" type="submit">Sí, darme de baja</button>
            </form>
        @endif
        <p class="muted small"><a href="{{ route('privacidad') }}">Política de tratamiento de datos personales</a></p>
    </div>
</main>
</body>
</html>
