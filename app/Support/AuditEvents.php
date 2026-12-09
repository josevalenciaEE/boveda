<?php

namespace App\Support;

/**
 * Catálogo de eventos de la bitácora: nombre legible, categoría y nivel.
 * Los de categoría "seguridad" alimentan la pestaña Seguridad de Auditoría.
 */
final class AuditEvents
{
    public const CATEGORIES = [
        'acceso' => 'Acceso',
        'cuenta' => 'Cuenta',
        'productos' => 'Productos',
        'datos' => 'Bases de datos',
        'calendario' => 'Calendario',
        'mercado' => 'Mercado Público',
        'ventas' => 'Ventas',
        'administracion' => 'Administración',
        'seguridad' => 'Seguridad',
        'sistema' => 'Sistema',
    ];

    /** evento => [etiqueta, categoría, nivel (baja|media|alta)] */
    public const EVENTS = [
        'login.exitoso' => ['Inicio de sesión', 'acceso', 'baja'],
        'logout' => ['Cierre de sesión', 'acceso', 'baja'],
        'dispositivo.nuevo' => ['Inicio desde un navegador nuevo', 'acceso', 'media'],

        'login.fallido' => ['Intento de acceso fallido', 'seguridad', 'media'],
        'login.bloqueado' => ['Cuenta bloqueada por intentos fallidos', 'seguridad', 'alta'],
        'recuperacion.2fa_fallido' => ['Código 2FA incorrecto en recuperación', 'seguridad', 'alta'],
        'perfil.contrasena_incorrecta' => ['Contraseña actual incorrecta en Mi perfil', 'seguridad', 'media'],
        'acceso.denegado' => ['Acceso denegado a un recurso protegido', 'seguridad', 'alta'],
        'enlace.invalido' => ['Uso de enlace inválido o vencido', 'seguridad', 'media'],
        'csrf.invalido' => ['Solicitud con token de seguridad inválido', 'seguridad', 'media'],
        'limite.excedido' => ['Límite de solicitudes excedido', 'seguridad', 'alta'],

        'invitacion.creada' => ['Invitación enviada', 'cuenta', 'baja'],
        'activacion.llaves_registradas' => ['Llaves de cifrado registradas', 'cuenta', 'baja'],
        'activacion.completada' => ['Cuenta activada', 'cuenta', 'baja'],
        'organizacion.llave_creada' => ['Llave de recuperación de la organización creada', 'cuenta', 'media'],
        'recuperacion.solicitada' => ['Recuperación de acceso solicitada', 'cuenta', 'media'],
        'recuperacion.completada' => ['Acceso recuperado con clave de recuperación', 'cuenta', 'media'],
        'recuperacion.ayuda_solicitada' => ['Solicitud de recuperación asistida', 'cuenta', 'media'],
        'perfil.nombre_actualizado' => ['Nombre actualizado', 'cuenta', 'baja'],
        'perfil.contrasena_cambiada' => ['Contraseña maestra cambiada', 'cuenta', 'media'],
        'boveda.transferida' => ['Bóveda transferida', 'cuenta', 'media'],
        'perfil.cuenta_eliminada' => ['Cuenta eliminada por su titular', 'cuenta', 'media'],

        'producto.creado' => ['Producto creado', 'productos', 'baja'],
        'producto.editado' => ['Producto editado', 'productos', 'baja'],
        'producto.eliminado' => ['Producto eliminado', 'productos', 'baja'],
        'producto.compartido' => ['Producto compartido', 'productos', 'baja'],
        'producto.acceso_revocado' => ['Acceso a producto revocado', 'productos', 'baja'],

        'lista.creada' => ['Base de datos creada', 'datos', 'baja'],
        'lista.editada' => ['Base de datos editada', 'datos', 'baja'],
        'lista.eliminada' => ['Base de datos eliminada', 'datos', 'media'],
        'lista.compartida' => ['Base de datos compartida', 'datos', 'media'],
        'lista.acceso_revocado' => ['Acceso a base de datos revocado', 'datos', 'baja'],
        'lista.exportada' => ['Base de datos exportada', 'datos', 'media'],
        'registros.guardados' => ['Registros agregados o actualizados', 'datos', 'baja'],
        'registros.eliminados' => ['Registros eliminados', 'datos', 'baja'],
        'solicitud.registrada' => ['Solicitud de derechos del titular registrada', 'datos', 'media'],
        'solicitud.revisada' => ['Revisión de bases por solicitud de derechos', 'datos', 'media'],
        'solicitud.prorrogada' => ['Plazo de solicitud de derechos prorrogado', 'datos', 'media'],
        'solicitud.certificado' => ['Certificado de solicitud de derechos emitido', 'datos', 'media'],
        'solicitud.cerrada' => ['Solicitud de derechos cerrada', 'datos', 'media'],

        'calendario.creado' => ['Agenda creada', 'calendario', 'baja'],
        'calendario.editado' => ['Agenda editada (nombre o etiquetas)', 'calendario', 'baja'],
        'calendario.compartido' => ['Agenda compartida', 'calendario', 'media'],
        'calendario.acceso_revocado' => ['Acceso a agenda revocado', 'calendario', 'baja'],
        'calendario.invitacion_solicitada' => ['Invitación externa a agenda solicitada', 'calendario', 'media'],
        'calendario.invitacion_aprobada' => ['Invitación externa a agenda aprobada', 'administracion', 'media'],
        'calendario.invitacion_rechazada' => ['Invitación externa a agenda rechazada', 'administracion', 'baja'],
        'calendario.invitacion_cancelada' => ['Invitación externa a agenda cancelada', 'calendario', 'baja'],
        'calendario.exportado' => ['Calendario exportado', 'calendario', 'media'],
        'subtarea.creada' => ['Subtarea creada', 'calendario', 'baja'],
        'sync.dispositivo_vinculado' => ['Dispositivo vinculado para trabajar sin conexión', 'calendario', 'media'],
        'sync.dispositivo_revocado' => ['Dispositivo sin conexión desvinculado', 'calendario', 'media'],
        'sync.realizada' => ['Sincronización desde dispositivo sin conexión', 'calendario', 'baja'],
        'tarea.creada' => ['Tarea creada', 'calendario', 'baja'],
        'tarea.editada' => ['Tarea editada', 'calendario', 'baja'],
        'tarea.estado' => ['Estado de tarea cambiado', 'calendario', 'baja'],
        'tarea.eliminada' => ['Tarea eliminada', 'calendario', 'baja'],
        'adjunto.subido' => ['Adjunto subido', 'calendario', 'baja'],
        'adjunto.eliminado' => ['Adjunto eliminado', 'calendario', 'baja'],

        'mercado.alerta_creada' => ['Alerta de licitaciones creada', 'mercado', 'baja'],
        'mercado.alerta_eliminada' => ['Alerta de licitaciones eliminada', 'mercado', 'baja'],
        'mercado.exportado' => ['Resultados de licitaciones exportados', 'mercado', 'baja'],
        'mercado.historico_solicitado' => ['Búsqueda histórica de licitaciones solicitada', 'mercado', 'baja'],
        'mercado.sincronizacion_solicitada' => ['Sincronización con Mercado Público solicitada', 'administracion', 'baja'],

        'ventas.base_creada' => ['Base Leads de Ventas creada', 'ventas', 'baja'],
        'ventas.base_compartida' => ['Base Leads sellada para supervisores u organización', 'ventas', 'media'],
        'ventas.prospecto_creado' => ['Prospecto creado', 'ventas', 'baja'],
        'ventas.etapa' => ['Etapa de prospecto cambiada', 'ventas', 'baja'],
        'ventas.prospecto_eliminado' => ['Prospecto eliminado', 'ventas', 'baja'],
        'ventas.reasignados' => ['Prospectos reasignados', 'ventas', 'media'],
        'catalogo.editado' => ['Catálogo de productos editado', 'ventas', 'baja'],
        'cotizacion.creada' => ['Cotización creada', 'ventas', 'baja'],
        'cotizacion.editada' => ['Cotización editada', 'ventas', 'baja'],
        'cotizacion.por_aprobar' => ['Cotización enviada a aprobación', 'ventas', 'baja'],
        'cotizacion.emitida' => ['Cotización emitida', 'ventas', 'baja'],
        'cotizacion.aprobada' => ['Cotización aprobada', 'ventas', 'media'],
        'cotizacion.devuelta' => ['Cotización devuelta para corregir', 'ventas', 'baja'],
        'cotizacion.reabierta' => ['Cotización vuelta a borrador', 'ventas', 'baja'],
        'cotizacion.enviada' => ['Cotización enviada al cliente', 'ventas', 'baja'],
        'cotizacion.aceptada' => ['Cotización aceptada', 'ventas', 'media'],
        'cotizacion.rechazada' => ['Cotización rechazada', 'ventas', 'baja'],
        'cotizacion.vencida' => ['Cotización vencida', 'ventas', 'baja'],
        'cotizacion.eliminada' => ['Cotización eliminada', 'ventas', 'baja'],
        'cotizacion.descargada' => ['PDF de cotización descargado', 'ventas', 'baja'],
        'buzon.recibido' => ['Prospecto recibido en el buzón desde un sitio web', 'ventas', 'baja'],
        'buzon.asignado' => ['Prospecto del buzón asignado', 'ventas', 'baja'],
        'buzon.descartado' => ['Prospecto del buzón descartado', 'ventas', 'baja'],
        'academia.recibido' => ['Cambios recibidos desde la Academia (cifrados al llegar)', 'datos', 'baja'],
        'academia.incorporado' => ['Cambios de la Academia incorporados a las bases de datos', 'datos', 'baja'],
        'ventas.organizacion_abierta' => ['Base Leads abierta con la llave de la organización', 'ventas', 'alta'],
        'ventas.plantilla' => ['Plantilla de seguimiento al cliente editada', 'ventas', 'baja'],
        'ventas.seguimientos_programados' => ['Cola diaria de seguimientos al cliente armada', 'ventas', 'baja'],
        'ventas.seguimiento_enviado' => ['Correo de seguimiento enviado al cliente', 'ventas', 'baja'],
        'ventas.seguimiento_cancelado' => ['Correo de seguimiento cancelado', 'ventas', 'baja'],
        'ventas.acuse' => ['Acuse de recibo enviado al prospecto', 'ventas', 'baja'],
        'ventas.baja' => ['Prospecto se dio de baja de los correos', 'ventas', 'media'],
        'ventas.baja_revertida' => ['Baja de correos levantada (volvió a aceptar)', 'ventas', 'media'],

        'ayuda.pregunta_creada' => ['Pregunta del asistente creada', 'administracion', 'baja'],
        'ayuda.pregunta_editada' => ['Pregunta del asistente editada', 'administracion', 'baja'],
        'ayuda.pregunta_eliminada' => ['Pregunta del asistente eliminada', 'administracion', 'baja'],
        'ayuda.exportada' => ['Banco del asistente exportado', 'administracion', 'baja'],
        'ayuda.importada' => ['Banco del asistente importado', 'administracion', 'media'],

        'usuario.editado' => ['Perfil editado por administrador', 'administracion', 'media'],
        'usuario.modulos' => ['Módulos asignados cambiados', 'administracion', 'media'],
        'usuario.rol_ventas' => ['Rol en Ventas cambiado', 'administracion', 'media'],
        'usuario.suspendido' => ['Cuenta suspendida', 'administracion', 'media'],
        'usuario.reactivado' => ['Cuenta reactivada', 'administracion', 'media'],
        'usuario.eliminado' => ['Cuenta eliminada por administrador', 'administracion', 'alta'],
        'auditoria.exportada' => ['Bitácora exportada', 'administracion', 'media'],
        'incidente.registrado' => ['Incidente de seguridad registrado', 'administracion', 'alta'],
        'incidente.actualizado' => ['Incidente de seguridad actualizado', 'administracion', 'media'],
    ];

    public static function label(string $event): string
    {
        return self::EVENTS[$event][0] ?? $event;
    }

    public static function category(string $event): string
    {
        return self::EVENTS[$event][1] ?? 'sistema';
    }

    public static function level(string $event): string
    {
        return self::EVENTS[$event][2] ?? 'baja';
    }

    /** @return string[] */
    public static function ofCategory(string $category): array
    {
        return array_keys(array_filter(self::EVENTS, fn ($e) => $e[1] === $category));
    }

    /** Navegador y sistema en palabras simples, a partir del user-agent. */
    public static function device(?string $ua): string
    {
        if (! $ua) {
            return '—';
        }
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') => 'Opera',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'Otro navegador',
        };
        $os = match (true) {
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Mac OS') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'otro sistema',
        };

        return "{$browser} en {$os}";
    }
}
