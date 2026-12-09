<!DOCTYPE html>
<html lang="es">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;padding:24px 16px;background:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.55;color:#1f2933">
<div style="max-width:600px;margin:0 auto">
@foreach (preg_split("/\n{2,}/", trim($cuerpo)) as $parrafo)
<p style="margin:0 0 14px">{!! nl2br(e($parrafo)) !!}</p>
@endforeach
<p style="margin:28px 0 0;padding-top:12px;border-top:1px solid #e4e7eb;font-size:12px;line-height:1.5;color:#6b7280">
Recibes este correo porque nos dejaste tus datos de contacto en {{ $empresa }}.
Si no quieres recibir más correos, <a href="{{ $baja }}" style="color:#6b7280">date de baja aquí</a>.
</p>
</div>
</body>
</html>
