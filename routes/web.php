<?php

use App\Http\Controllers\ActivationController;
use App\Http\Controllers\BuzonController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\DataListController;
use App\Http\Controllers\DataRequestController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\ModuleController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Admin\MercadoPublicoController as AdminMercadoController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\MercadoPublicoController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\RecoveryController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\SalesQuoteController;
use App\Http\Controllers\SalesReportController;
use App\Http\Controllers\VaultController;
use App\Http\Controllers\VaultItemController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route(auth()->check() ? auth()->user()->homeRoute() : 'login'));
// Hoja de estilo pública: sin sesión ni cookies. Si pasara por la sesión, quedaría como "página anterior"
// y los formularios que vuelven atrás (back()) terminarían mostrando este CSS.
Route::get('/marca.css', [PublicController::class, 'brandCss'])->name('marca.css')->withoutMiddleware([
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestForgery',
    'Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken',
    'Illuminate\\Foundation\\Http\\Middleware\\VerifyCsrfToken',
]);
Route::get('/privacidad', [PublicController::class, 'privacy'])->name('privacidad');

// Buzón de prospectos: formulario público para incrustar (iframe) en los sitios de config/buzon.php.
// Sin sesión ni cookies (va dentro de otro dominio); el envío llega cifrado desde el navegador del visitante.
$sinSesion = [
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestForgery',
    'Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken',
    'Illuminate\\Foundation\\Http\\Middleware\\VerifyCsrfToken',
];
Route::get('/formulario/{sitio}', [BuzonController::class, 'form'])->middleware('throttle:60,1')->withoutMiddleware($sinSesion)->name('buzon.formulario');
Route::post('/formulario/{sitio}', [BuzonController::class, 'submit'])->middleware('throttle:20,1')->withoutMiddleware($sinSesion)->name('buzon.enviar');
// Buzón por webhook: formularios propios del sitio (WPForms…) con la llave de conexión del sitio
Route::get('/api/buzon/{sitio}', [\App\Http\Controllers\BuzonWebhookController::class, 'ping'])->middleware('throttle:30,1')->withoutMiddleware($sinSesion)->name('buzon.webhook.ping');
// Baja de los correos de seguimiento al cliente (enlace firmado, sin sesión)
Route::get('/baja/{h}', [\App\Http\Controllers\BajaController::class, 'show'])->middleware(['signed', 'throttle:30,1'])->withoutMiddleware($sinSesion)->name('ventas.baja');
Route::post('/baja/{h}', [\App\Http\Controllers\BajaController::class, 'confirm'])->middleware(['signed', 'throttle:30,1'])->withoutMiddleware($sinSesion)->name('ventas.baja.confirmar');
Route::post('/api/buzon/{sitio}', [\App\Http\Controllers\BuzonWebhookController::class, 'receive'])->middleware('throttle:60,1')->withoutMiddleware($sinSesion)->name('buzon.webhook');
// Academia Efecto Educativo: entrega los cambios de sus cuentas con su llave de conexión (config/academia.php)
Route::get('/api/academia', [\App\Http\Controllers\AcademiaController::class, 'ping'])->middleware('throttle:30,1')->withoutMiddleware($sinSesion)->name('academia.ping');
Route::post('/api/academia', [\App\Http\Controllers\AcademiaController::class, 'receive'])->middleware('throttle:60,1')->withoutMiddleware($sinSesion)->name('academia.recibir');

// Acceso
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login/parametros', [LoginController::class, 'params'])->name('login.params');
    Route::post('/login', [LoginController::class, 'password'])->name('login.password');
    Route::post('/login/2fa', [LoginController::class, 'twoFactor'])->name('login.2fa');

    // Activación por invitación
    Route::get('/activar/{token}', [ActivationController::class, 'show'])->name('activar');
    Route::post('/activar/{token}', [ActivationController::class, 'store'])->name('activar.store');
    Route::post('/activar/{token}/2fa', [ActivationController::class, 'confirm'])->name('activar.2fa');

    // Recuperación de acceso
    Route::get('/recuperar', [RecoveryController::class, 'create'])->name('recuperar');
    Route::post('/recuperar', [RecoveryController::class, 'send'])->name('recuperar.send');
    Route::get('/recuperar/{token}', [RecoveryController::class, 'show'])->name('recuperar.show');
    Route::post('/recuperar/{token}/verificar', [RecoveryController::class, 'verify'])->name('recuperar.verify');
    Route::post('/recuperar/{token}', [RecoveryController::class, 'complete'])->name('recuperar.complete');
    Route::post('/recuperar/{token}/ayuda', [RecoveryController::class, 'help'])->name('recuperar.help');
});

// Área autenticada
Route::middleware(['auth', 'activo'])->group(function () {
    Route::get('/inicio', fn () => redirect()->route(auth()->user()->homeRoute()))->name('inicio');
    Route::get('/api/cuenta/llaves', [VaultController::class, 'keys'])->name('cuenta.llaves');
    Route::post('/salir', [LoginController::class, 'logout'])->name('logout');

    // Lecturas que también usa Mi perfil (transferir la bóveda): solo devuelven sobres cifrados propios o compartidos
    Route::middleware('throttle:120,1')->group(function () {
        Route::get('/api/boveda/items', [VaultItemController::class, 'index'])->name('items.index');
        Route::get('/api/boveda/destinatarios', [VaultItemController::class, 'recipients'])->name('items.recipients');
        Route::get('/api/listas', [DataListController::class, 'index'])->name('listas.index');
    });

    // Mis claves de aplicación (productos cifrados)
    Route::middleware('modulo:claves')->group(function () {
        Route::get('/boveda', [VaultController::class, 'index'])->name('boveda');
        Route::prefix('/api/boveda')->middleware('throttle:120,1')->group(function () {
            Route::post('/items', [VaultItemController::class, 'store'])->name('items.store');
            Route::put('/items/{uuid}', [VaultItemController::class, 'update'])->name('items.update');
            Route::delete('/items/{uuid}', [VaultItemController::class, 'destroy'])->name('items.destroy');
            Route::put('/items/{uuid}/llave', [VaultItemController::class, 'normalizeKey'])->name('items.key');
            Route::post('/items/{uuid}/compartir', [VaultItemController::class, 'share'])->name('items.share');
            Route::post('/items/{uuid}/revocar', [VaultItemController::class, 'revoke'])->name('items.revoke');
        });
    });

    // Bases de datos internas (cifradas)
    Route::middleware('modulo:listas')->group(function () {
        Route::get('/bases-de-datos', [DataListController::class, 'page'])->name('listas');
        Route::prefix('/api/listas')->middleware('throttle:240,1')->group(function () {
            Route::post('/', [DataListController::class, 'store'])->name('listas.store');
            Route::put('/{uuid}', [DataListController::class, 'update'])->name('listas.update');
            Route::delete('/{uuid}', [DataListController::class, 'destroy'])->name('listas.destroy');
            Route::put('/{uuid}/llave', [DataListController::class, 'normalizeKey'])->name('listas.key');
            Route::get('/{uuid}/registros', [DataListController::class, 'records'])->name('listas.records');
            Route::post('/{uuid}/registros', [DataListController::class, 'upsertRecords'])->name('listas.records.upsert');
            Route::post('/{uuid}/registros/eliminar', [DataListController::class, 'deleteRecords'])->name('listas.records.delete');
            Route::post('/{uuid}/exportada', [DataListController::class, 'exported'])->name('listas.exported');
            Route::post('/{uuid}/compartir', [DataListController::class, 'share'])->name('listas.share');
            Route::post('/{uuid}/revocar', [DataListController::class, 'revoke'])->name('listas.revoke');
        });
        // Cambios de la Academia que esperan incorporarse (solo la responsable de la integración)
        Route::prefix('/api/academia')->middleware('throttle:60,1')->group(function () {
            Route::get('/pendientes', [\App\Http\Controllers\AcademiaController::class, 'pending'])->name('academia.pendientes');
            Route::post('/procesados', [\App\Http\Controllers\AcademiaController::class, 'processed'])->name('academia.procesados');
        });
        // Solicitudes de derechos del titular (Ley 21.719): cada persona revisa sus bases; los administradores gestionan
        Route::prefix('/api/solicitudes')->middleware('throttle:60,1')->group(function () {
            Route::get('/', [DataRequestController::class, 'index'])->name('solicitudes.index');
            Route::post('/', [DataRequestController::class, 'store'])->name('solicitudes.store');
            Route::post('/{folio}/revision', [DataRequestController::class, 'review'])->name('solicitudes.review');
            Route::post('/{folio}/prorroga', [DataRequestController::class, 'extend'])->name('solicitudes.extend');
            Route::get('/{folio}/anexos', [DataRequestController::class, 'annexes'])->name('solicitudes.annexes');
            Route::post('/{folio}/certificado', [DataRequestController::class, 'certificate'])->name('solicitudes.certificate');
            Route::post('/{folio}/cerrar', [DataRequestController::class, 'close'])->name('solicitudes.close');
        });
    });

    // Calendario (tareas cifradas; fechas, estado y responsables en claro para avisos)
    Route::middleware('modulo:calendario')->group(function () {
        Route::get('/calendario', [CalendarController::class, 'page'])->name('calendario');
        Route::prefix('/api/calendario')->middleware('throttle:240,1')->group(function () {
            Route::get('/', [CalendarController::class, 'state'])->name('calendario.state');
            Route::post('/', [CalendarController::class, 'store'])->name('calendario.store');
            Route::put('/preferencias', [CalendarController::class, 'digest'])->name('calendario.digest');
            Route::post('/exportado', [CalendarController::class, 'exported'])->name('calendario.exported');
            Route::get('/tareas', [CalendarController::class, 'tasks'])->name('calendario.tasks');
            Route::post('/tareas', [CalendarController::class, 'storeTask'])->name('calendario.tasks.store');
            Route::get('/tareas/{uuid}', [CalendarController::class, 'showTask'])->name('calendario.tasks.show');
            Route::put('/tareas/{uuid}', [CalendarController::class, 'updateTask'])->name('calendario.tasks.update');
            Route::post('/tareas/{uuid}/estado', [CalendarController::class, 'setStatus'])->name('calendario.tasks.status');
            Route::delete('/tareas/{uuid}', [CalendarController::class, 'destroyTask'])->name('calendario.tasks.destroy');
            Route::post('/tareas/{uuid}/adjuntos', [CalendarController::class, 'upload'])->middleware('throttle:30,1')->name('calendario.attachments.store');
            Route::get('/adjuntos/{uuid}', [CalendarController::class, 'download'])->name('calendario.attachments.show');
            Route::delete('/adjuntos/{uuid}', [CalendarController::class, 'destroyAttachment'])->name('calendario.attachments.destroy');
            Route::delete('/invitaciones/{invitation}', [CalendarController::class, 'cancelInvitation'])->name('calendario.invitations.destroy');
            Route::post('/invitaciones/{invitation}/completar', [CalendarController::class, 'completeInvitation'])->name('calendario.invitations.complete');
            Route::put('/{uuid}', [CalendarController::class, 'update'])->name('calendario.update');
            Route::post('/{uuid}/compartir', [CalendarController::class, 'share'])->name('calendario.share');
            Route::post('/{uuid}/revocar', [CalendarController::class, 'revoke'])->name('calendario.revoke');
            Route::post('/{uuid}/invitar', [CalendarController::class, 'invite'])->middleware('throttle:10,1')->name('calendario.invite');
            Route::post('/dispositivos', [DeviceController::class, 'store'])->middleware('throttle:10,1')->name('calendario.devices.store');
        });
    });

    // Ventas: prospectos cifrados en la base "Leads" de cada vendedor; el servidor guarda solo el embudo
    Route::middleware('modulo:ventas')->group(function () {
        Route::get('/ventas', [SalesController::class, 'page'])->name('ventas');
        Route::prefix('/api/ventas')->middleware('throttle:240,1')->group(function () {
            Route::get('/', [SalesController::class, 'state'])->name('ventas.state');
            Route::post('/base', [SalesController::class, 'createBase'])->name('ventas.base');
            Route::put('/preferencias', [SalesController::class, 'preferences'])->name('ventas.preferences');
            // catálogo, cotizaciones y reportes (fase B)
            Route::get('/catalogo', [SalesQuoteController::class, 'catalog'])->name('ventas.catalog');
            Route::post('/catalogo', [SalesQuoteController::class, 'saveCatalog'])->name('ventas.catalog.save');
            Route::delete('/catalogo/{id}', [SalesQuoteController::class, 'deleteProduct'])->whereNumber('id')->name('ventas.catalog.delete');
            Route::get('/cotizaciones', [SalesQuoteController::class, 'index'])->name('ventas.quotes');
            Route::post('/cotizaciones', [SalesQuoteController::class, 'store'])->name('ventas.quotes.store');
            Route::put('/cotizaciones/{uuid}', [SalesQuoteController::class, 'update'])->name('ventas.quotes.update');
            Route::delete('/cotizaciones/{uuid}', [SalesQuoteController::class, 'destroy'])->name('ventas.quotes.destroy');
            foreach (['emitir' => 'emit', 'aprobar' => 'approve', 'devolver' => 'sendBack', 'editar' => 'reopen', 'enviada' => 'markSent', 'aceptada' => 'accept', 'rechazada' => 'reject', 'descargada' => 'downloaded'] as $path => $method) {
                Route::post("/cotizaciones/{uuid}/{$path}", [SalesQuoteController::class, $method])->name("ventas.quotes.{$method}");
            }
            Route::get('/reportes', [SalesReportController::class, 'report'])->middleware('throttle:30,1')->name('ventas.reports');
            Route::get('/plantillas', [\App\Http\Controllers\SalesFollowupController::class, 'templates'])->name('ventas.templates');
            Route::put('/plantillas/{tipo}', [\App\Http\Controllers\SalesFollowupController::class, 'saveTemplate'])->name('ventas.templates.save');
            Route::delete('/plantillas/{tipo}', [\App\Http\Controllers\SalesFollowupController::class, 'resetTemplate'])->name('ventas.templates.reset');
            Route::post('/plantillas/{tipo}/probar', [\App\Http\Controllers\SalesFollowupController::class, 'testTemplate'])->middleware('throttle:10,1')->name('ventas.templates.test');
            Route::post('/saludos', [\App\Http\Controllers\SalesFollowupController::class, 'greetings'])->name('ventas.greetings');
            Route::get('/seguimientos/{uuid}', [\App\Http\Controllers\SalesFollowupController::class, 'show'])->name('ventas.followups.show');
            Route::put('/seguimientos/{uuid}', [\App\Http\Controllers\SalesFollowupController::class, 'edit'])->name('ventas.followups.edit');
            Route::post('/seguimientos/{uuid}/cancelar', [\App\Http\Controllers\SalesFollowupController::class, 'cancel'])->name('ventas.followups.cancel');
            Route::post('/seguimientos/{uuid}/enviar', [\App\Http\Controllers\SalesFollowupController::class, 'sendNow'])->middleware('throttle:20,1')->name('ventas.followups.send');
            Route::post('/buzon/sellar', [SalesController::class, 'inboxSeal'])->name('ventas.inbox.seal');
            Route::post('/buzon/{uuid}/asignar', [SalesController::class, 'inboxAssign'])->name('ventas.inbox.assign');
            Route::delete('/buzon/{uuid}', [SalesController::class, 'inboxDiscard'])->name('ventas.inbox.discard');
            Route::post('/base/{uuid}/sellar', [SalesController::class, 'seal'])->name('ventas.seal');
            Route::put('/base/{uuid}', [SalesController::class, 'updateBase'])->name('ventas.base.update');
            Route::get('/base/{uuid}/registros', [SalesController::class, 'records'])->name('ventas.records');
            Route::post('/prospectos', [SalesController::class, 'store'])->name('ventas.store');
            Route::put('/prospectos/{uuid}', [SalesController::class, 'update'])->name('ventas.update');
            Route::delete('/prospectos/{uuid}', [SalesController::class, 'destroy'])->name('ventas.destroy');
            Route::post('/reasignar', [SalesController::class, 'reassign'])->middleware('throttle:30,1')->name('ventas.reassign');
            Route::get('/organizacion', [SalesController::class, 'organization'])->middleware('throttle:20,1')->name('ventas.org');
            Route::get('/organizacion/{uuid}/registros', [SalesController::class, 'organizationRecords'])->middleware('throttle:60,1')->name('ventas.org.records');
        });
    });

    // Mercado Público: licitaciones de ChileCompra (datos públicos; alertas propias de cada persona)
    Route::prefix('/mercado-publico')->middleware('modulo:mercado_publico')->name('mercado.')->group(function () {
        Route::get('/', [MercadoPublicoController::class, 'buscar'])->name('buscar');
        Route::get('/avanzada', [MercadoPublicoController::class, 'avanzada'])->name('avanzada');
        Route::get('/compras', [MercadoPublicoController::class, 'compras'])->name('compras');
        Route::get('/licitacion/{licitacion}', [MercadoPublicoController::class, 'verLicitacion'])->name('ver');
        Route::get('/alertas', [MercadoPublicoController::class, 'misAlertas'])->name('alertas');
        Route::get('/alertas/{alerta}/editar', [MercadoPublicoController::class, 'editarAlerta'])->name('alerta.editar');
        Route::middleware('throttle:30,1')->group(function () {
            Route::post('/buscar-natural', [MercadoPublicoController::class, 'buscarNatural'])->name('buscar-natural');
            Route::post('/alertas', [MercadoPublicoController::class, 'guardarBusqueda'])->name('guardar-busqueda');
            Route::post('/alertas/avanzada', [MercadoPublicoController::class, 'guardarBusquedaAvanzada'])->name('guardar-busqueda-avanzada');
            Route::post('/alertas/{alerta}/estado', [MercadoPublicoController::class, 'toggleAlerta'])->name('alerta.toggle');
            Route::put('/alertas/{alerta}', [MercadoPublicoController::class, 'actualizarAlerta'])->name('alerta.actualizar');
            Route::delete('/alertas/{alerta}', [MercadoPublicoController::class, 'eliminarAlerta'])->name('alerta.eliminar');
        });
        // Exportaciones (consultas pesadas): límite más estricto
        Route::middleware('throttle:10,1')->group(function () {
            Route::get('/exportar', [MercadoPublicoController::class, 'exportar'])->name('exportar');
            Route::get('/exportar-pdf', [MercadoPublicoController::class, 'exportarPdf'])->name('exportar-pdf');
            Route::get('/exportar-avanzada', [MercadoPublicoController::class, 'exportarAvanzada'])->name('exportar-avanzada');
            Route::get('/exportar-avanzada-pdf', [MercadoPublicoController::class, 'exportarAvanzadaPdf'])->name('exportar-avanzada-pdf');
        });
    });
    Route::prefix('/admin/mercado-publico')->middleware(['admin', 'modulo:mercado_publico'])->group(function () {
        Route::get('/', [AdminMercadoController::class, 'index'])->name('admin.mercado');
        Route::post('/sincronizar', [AdminMercadoController::class, 'sincronizar'])->middleware('throttle:5,1')->name('admin.mercado.sincronizar');
    });

    // Mi perfil (siempre disponible)
    Route::get('/perfil', [ProfileController::class, 'show'])->name('perfil');
    Route::put('/perfil/nombre', [ProfileController::class, 'updateName'])->name('perfil.nombre');
    Route::middleware('throttle:20,1')->group(function () {
        Route::post('/perfil/contrasena', [ProfileController::class, 'changePassword'])->name('perfil.contrasena');
        Route::post('/perfil/transferir', [ProfileController::class, 'transfer'])->name('perfil.transferir');
        Route::delete('/perfil', [ProfileController::class, 'destroy'])->name('perfil.eliminar');
        Route::delete('/perfil/dispositivos/{uuid}', [DeviceController::class, 'destroy'])->name('perfil.dispositivos.destroy');
    });

    // Administración de perfiles
    Route::prefix('/admin/usuarios')->middleware(['admin', 'modulo:usuarios'])->group(function () {
        Route::get('/', [AdminUserController::class, 'index'])->name('admin.usuarios');
        Route::post('/', [AdminUserController::class, 'store'])->name('admin.usuarios.store');
        Route::get('/{user}/editar', [AdminUserController::class, 'edit'])->name('admin.usuarios.edit');
        Route::put('/{user}', [AdminUserController::class, 'update'])->name('admin.usuarios.update');
        Route::post('/{user}/suspender', [AdminUserController::class, 'suspend'])->name('admin.usuarios.suspend');
        Route::post('/{user}/reactivar', [AdminUserController::class, 'reactivate'])->name('admin.usuarios.reactivate');
        Route::post('/{user}/reenviar', [AdminUserController::class, 'resend'])->name('admin.usuarios.resend');
        Route::delete('/{user}', [AdminUserController::class, 'destroy'])->name('admin.usuarios.destroy');
        Route::post('/solicitudes/{invitation}/aprobar', [AdminUserController::class, 'approveCalendarInvitation'])->name('admin.solicitudes.aprobar');
        Route::post('/solicitudes/{invitation}/rechazar', [AdminUserController::class, 'rejectCalendarInvitation'])->name('admin.solicitudes.rechazar');
    });

    // Asignar módulos (siempre disponible para administradores: evita quedar sin acceso)
    Route::prefix('/admin/modulos')->middleware('admin')->group(function () {
        Route::get('/', [ModuleController::class, 'index'])->name('admin.modulos');
        Route::put('/', [ModuleController::class, 'update'])->name('admin.modulos.update');
    });

    // Asistente de ayuda (todas las personas con sesión): solo las preguntas de su perfil
    Route::prefix('/api/ayuda')->middleware('throttle:60,1')->group(function () {
        Route::get('/', [\App\Http\Controllers\AyudaController::class, 'index'])->name('ayuda.index');
        Route::post('/consulta', [\App\Http\Controllers\AyudaController::class, 'consulta'])->name('ayuda.consulta');
        Route::post('/{id}/voto', [\App\Http\Controllers\AyudaController::class, 'voto'])->whereNumber('id')->name('ayuda.voto');
    });

    // Administración → ChatBot (banco de preguntas del asistente)
    Route::middleware('admin')->group(function () {
        Route::get('/admin/chatbot', [\App\Http\Controllers\Admin\ChatbotController::class, 'page'])->name('admin.chatbot');
        Route::prefix('/api/admin/ayuda')->middleware('throttle:120,1')->group(function () {
            $c = \App\Http\Controllers\Admin\ChatbotController::class;
            Route::get('/', [$c, 'state'])->name('admin.chatbot.state');
            Route::post('/', [$c, 'store'])->name('admin.chatbot.store');
            Route::get('/exportar', [$c, 'export'])->name('admin.chatbot.export');
            Route::post('/importar', [$c, 'import'])->name('admin.chatbot.import');
            Route::put('/{id}', [$c, 'update'])->whereNumber('id')->name('admin.chatbot.update');
            Route::delete('/{id}', [$c, 'destroy'])->whereNumber('id')->name('admin.chatbot.destroy');
            Route::post('/pendientes/{id}/resolver', [$c, 'resolve'])->whereNumber('id')->name('admin.chatbot.resolve');
            Route::delete('/pendientes/{id}', [$c, 'discard'])->whereNumber('id')->name('admin.chatbot.discard');
        });
    });

    // Auditoría
    Route::prefix('/admin/auditoria')->middleware(['admin', 'modulo:auditoria'])->group(function () {
        Route::get('/', [AuditController::class, 'log'])->name('admin.auditoria.bitacora');
        Route::get('/exportar', [AuditController::class, 'export'])->name('admin.auditoria.exportar');
        Route::get('/estadisticas', [AuditController::class, 'stats'])->name('admin.auditoria.estadisticas');
        Route::get('/seguridad', [AuditController::class, 'security'])->name('admin.auditoria.seguridad');
        Route::get('/incidentes/nuevo', [AuditController::class, 'createIncident'])->name('admin.auditoria.incidente.create');
        Route::post('/incidentes', [AuditController::class, 'storeIncident'])->name('admin.auditoria.incidente.store');
        Route::get('/incidentes/{incident}', [AuditController::class, 'editIncident'])->name('admin.auditoria.incidente.edit');
        Route::put('/incidentes/{incident}', [AuditController::class, 'updateIncident'])->name('admin.auditoria.incidente.update');
    });
});
