@extends('layouts.app')
@section('title', 'Política de tratamiento de datos personales')
@section('body-class', 'doc')

{{--
    Plantilla basada en el art. 14 ter de la Ley 19.628 reformada por la Ley 21.719
    (vigente desde el 1 de diciembre de 2026). Debe revisarla el asesor legal de cada empresa.
--}}
@php($e = config('empresa'))

@section('content')
<article class="card prose">
    <h1>Política de tratamiento de datos personales</h1>
    <p class="muted">Versión {{ $e['politica_version'] }} · vigente desde {{ \Illuminate\Support\Carbon::parse($e['politica_fecha'])->format('d-m-Y') }}</p>

    <h2>1. Responsable</h2>
    <p>{{ $e['nombre'] }}@if($e['rut']), RUT {{ $e['rut'] }}@endif, representada legalmente por {{ $e['representante_legal'] ?: '—' }}.
        @if($e['encargado_datos']) Encargado/a de protección de datos: {{ $e['encargado_datos'] }}. @endif</p>

    <h2>2. Cómo contactarnos y ejercer tus derechos</h2>
    <p>Domicilio: {{ $e['direccion'] ?: '—' }}. Correo: <a href="mailto:{{ $e['email_datos'] }}">{{ $e['email_datos'] }}</a>.</p>

    <h2>3. Qué datos tratamos, de quién y para qué</h2>
    <ul>
        <li><strong>Titulares:</strong> personas a quienes {{ $e['nombre'] }} crea una cuenta en esta bóveda (colaboradores y personas autorizadas).</li>
        <li><strong>Datos de cuenta:</strong> nombre y correo electrónico. El correo se guarda cifrado.</li>
        <li><strong>Datos de seguridad:</strong> registros de inicio de sesión, dirección IP, navegador utilizado y eventos de seguridad, para proteger la cuenta y detectar accesos no autorizados.</li>
        <li><strong>Contenido de la bóveda:</strong> productos, usuarios, contraseñas y comentarios que tú ingresas. Se cifran en tu navegador antes de enviarse; {{ $e['nombre'] }} no puede leerlos.</li>
        <li><strong>Mercado Público (solo si el administrador te habilitó el módulo):</strong> el nombre, las palabras clave y los filtros de tus alertas y búsquedas históricas se guardan <em>sin cifrar</em>, porque el servidor necesita leerlos para revisar licitaciones nuevas y avisarte por correo. Las licitaciones son datos públicos de la Dirección ChileCompra y pueden incluir el nombre y RUT de proveedores adjudicados, tal como los publica esa fuente.</li>
        <li><strong>Ventas (solo si el administrador te habilitó el módulo):</strong> los datos de los prospectos (nombre, institución, contacto, notas) se cifran en el navegador dentro de la base "Leads" de cada vendedor y solo pueden leerlos ese vendedor, los supervisores de Ventas y, para reasignarlos, un administrador custodio de la llave de la organización. El servidor guarda sin cifrar solo lo necesario para el embudo: etapa, temperatura, puntaje, país, monto estimado, fechas de contacto y seguimiento, y el canal por el que el prospecto eligió ser contactado. El dato de ese canal (correo o número) se guarda cifrado con la llave del sistema, con la fecha y la versión de su consentimiento, para enviarle seguimientos; si pidió no ser contactado, no se guarda. Si eligió el correo, también se guardan cifrados con la llave del sistema su nombre e institución, para saludarle en los correos de seguimiento (acuse de recibo, seguimiento y vencimiento de cotizaciones y, solo con su consentimiento, reactivación). Cada correo trae un enlace para dejar de recibirlos; al usarlo, se marca "No contactar" y se guarda solo una huella cifrada del correo para no volver a escribirle. En las cotizaciones, los productos, cantidades, precios y totales se guardan sin cifrar; el nombre de la persona atendida, las observaciones y los datos de facturación y despacho se cifran igual que la ficha del prospecto.</li>
        <li><strong>Asistente de ayuda:</strong> las preguntas que escribes en <em>Ayuda</em> se responden en tu navegador. Si una no tiene respuesta, se guarda sin tu nombre ni tu cuenta (con correos y números ocultos), junto a tus perfiles y la página, para que el administrador agregue la respuesta; se elimina a los {{ config('ayuda.conservar_dias') }} días.</li>
        <li><strong>Formulario de contacto de los sitios web:</strong> lo que escribe quien nos contacta (nombre, institución, cargo, correo, WhatsApp, interés y mensaje) se cifra en su navegador y solo pueden leerlo los supervisores de Ventas para asignarlo a un vendedor. El servidor guarda sin cifrar el sitio de origen, el país y la fecha y versión del consentimiento; el dato del canal elegido se guarda cifrado con la llave del sistema. Lo que nadie asigna se elimina a los {{ config('buzon.conservar_dias') }} días. Si el sitio usa su propio formulario, los datos pasan por el servidor de ese sitio y la bóveda los cifra al recibirlos, sin guardar una copia legible.</li>
        <li><strong>Finalidad:</strong> permitir que guardes y compartas de forma segura credenciales de productos y servicios, y proteger tu cuenta.</li>
        <li><strong>Base de licitud:</strong> la relación contractual o de servicio que te vincula con {{ $e['nombre'] }}, y el interés legítimo en la seguridad de la información para los registros de seguridad. Tu aceptación de esta política queda registrada con su versión y fecha.</li>
        <li><strong>Origen:</strong> los datos de cuenta los ingresa el administrador al invitarte; el resto lo aportas tú o se genera al usar la plataforma. No usamos fuentes de acceso público para datos sobre ti; el módulo Mercado Público consulta la API pública de ChileCompra.</li>
    </ul>

    <h2>4. Destinatarios</h2>
    <p>No cedemos tus datos a terceros. Los datos se alojan en servidores de un proveedor de hosting ({{ $e['proveedor_hosting'] }}), que actúa como encargado de tratamiento, y el envío de correos se realiza por el servidor de correo del mismo proveedor.</p>

    <h2>5. Transferencias internacionales</h2>
    <p>{{ $e['ubicacion_servidores'] }}</p>

    <h2>6. Medidas de seguridad</h2>
    <ul>
        <li>Cifrado de conocimiento cero: el contenido de la bóveda se cifra con AES-256-GCM en tu navegador con llaves derivadas de tu contraseña maestra, que nunca se envía al servidor.</li>
        <li>Verificación en dos pasos obligatoria (TOTP), bloqueo ante intentos fallidos y alertas por correo de accesos nuevos.</li>
        <li>Conexión cifrada (HTTPS), cabeceras de seguridad estrictas y registro de auditoría sin contenido de la bóveda.</li>
        <li>Recuperación asistida: si pierdes tu contraseña maestra y tu clave de recuperación, el administrador puede restaurar tu acceso mediante una llave de la organización, solo tras verificar tu identidad. La operación queda registrada y se te notifica.</li>
    </ul>

    <h2>7. Plazos de conservación</h2>
    <p>Tus datos se conservan mientras tu cuenta esté vigente. Al eliminar la cuenta se borran de forma definitiva los datos de cuenta y el contenido de la bóveda. Los registros de seguridad se conservan {{ config('boveda.audit_retention_days') }} días. Los archivos adjuntos a tareas del calendario se eliminan del servidor a los {{ config('boveda.adjuntos.dias') }} días de subidos. Tus alertas de Mercado Público se borran al eliminarlas o al eliminar tu cuenta; las búsquedas históricas completadas, a los 90 días. Los prospectos de Ventas se conservan mientras sigan en gestión comercial o hasta que su titular pida la supresión u oposición; al eliminarlos se borran su ficha cifrada y sus datos del embudo. Las solicitudes de derechos (folio, tipo, datos de contacto del titular y resumen de lo realizado) se conservan {{ config('boveda.solicitudes.conservar_dias') }} días desde su cierre como constancia de cumplimiento; la copia de los datos que se prepara para el titular se elimina al cerrar la solicitud.</p>

    <h2>8. Tus derechos</h2>
    <p>Puedes solicitar el acceso, rectificación, supresión, oposición y portabilidad de tus datos personales, y el bloqueo temporal de su tratamiento, escribiendo a {{ $e['email_datos'] }}. Si tu solicitud es rechazada o no recibe respuesta oportuna, puedes recurrir ante la Agencia de Protección de Datos Personales.</p>
    <p>Cuando el tratamiento se base en tu consentimiento, puedes retirarlo en cualquier momento, sin afectar la licitud del tratamiento previo.</p>

    <h2>9. Decisiones automatizadas</h2>
    <p>No realizamos decisiones automatizadas ni elaboración de perfiles con tus datos.</p>

    <h2>10. Cambios a esta política</h2>
    <p>Si la modificamos, publicaremos la nueva versión con su fecha y te pediremos aceptarla al ingresar.</p>
</article>
@endsection
