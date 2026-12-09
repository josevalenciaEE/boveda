@extends('layouts.app', ['page' => 'resources/js/pages/calendario.js'])
@section('title', 'Calendario')

@section('topbar')
    <button type="button" class="btn small secondary" data-action="lock" title="Bloquear" hidden><svg class="i"><use href="#i-lock"/></svg><span class="btn-label">Bloquear</span></button>
@endsection

@section('content')
<section id="calendario">
    <script type="application/json" id="config">@json($config)</script>

    {{-- Bloqueado --}}
    <form class="card narrow" data-state="locked" hidden novalidate>
        <h2>Calendario bloqueado</h2>
        <p class="muted">Ingresa tu contraseña maestra para descifrar tus tareas en este navegador.</p>
        <label class="field">
            <span>Contraseña maestra</span>
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button class="btn" type="submit"><svg class="i"><use href="#i-lock"/></svg>Desbloquear</button>
        <p class="status" role="status" aria-live="polite"></p>
    </form>

    <div data-state="unlocked" hidden>
        <div class="cal-bar">
            <div class="cal-nav">
                <button type="button" class="btn small secondary" data-action="today">Hoy</button>
                <button type="button" class="icon-btn" data-action="prev" title="Anterior"><svg class="i"><use href="#i-back"/></svg><span class="sr">Anterior</span></button>
                <button type="button" class="icon-btn" data-action="next" title="Siguiente"><svg class="i"><use href="#i-next"/></svg><span class="sr">Siguiente</span></button>
                <h2 class="cal-title" data-cal-title aria-live="polite"></h2>
                <button type="button" class="sync-pill" data-action="sync-panel" data-sync-pill hidden></button>
            </div>
            <div class="seg-tabs" role="tablist" aria-label="Vista">
                <button type="button" role="tab" data-view-btn="month" aria-selected="true">Mes</button>
                <button type="button" role="tab" data-view-btn="week" aria-selected="false">Semana</button>
                <button type="button" role="tab" data-view-btn="day" aria-selected="false">Día</button>
                <button type="button" role="tab" data-view-btn="list" aria-selected="false">Lista</button>
            </div>
            <div class="cal-actions">
                <button type="button" class="btn" data-action="new-task"><svg class="i"><use href="#i-plus"/></svg>Nueva tarea</button>
                <button type="button" class="btn secondary" data-action="export"><svg class="i"><use href="#i-download"/></svg><span class="btn-label">Exportar</span></button>
                <button type="button" class="btn secondary" data-action="share"><svg class="i"><use href="#i-share"/></svg><span class="btn-label">Compartir</span></button>
                <button type="button" class="btn secondary" data-action="settings"><svg class="i"><use href="#i-tag"/></svg><span class="btn-label">Mi agenda</span></button>
            </div>
        </div>

        <div class="cal-filters" data-filters>
            <div class="chips" role="group" aria-label="Filtros rápidos" data-quick></div>
            <button type="button" class="btn small secondary filters-toggle" data-action="toggle-filters" aria-expanded="false" aria-controls="cal-more-filters"><svg class="i"><use href="#i-filter"/></svg>Más filtros</button>
            <div class="filter-row" id="cal-more-filters">
                <label class="search">
                    <svg class="i"><use href="#i-search"/></svg><span class="sr">Buscar tareas</span>
                    <input type="search" data-f="text" placeholder="Buscar en título, notas o responsables">
                </label>
                <select data-f="status" aria-label="Estado"></select>
                <select data-f="label" aria-label="Etiqueta"></select>
                <select data-f="assignee" aria-label="Responsable"></select>
                <select data-f="calendar" aria-label="Agenda"></select>
                <label class="check small"><input type="checkbox" data-f="hideClosed"><span>Ocultar finalizadas y canceladas</span></label>
                <button type="button" class="link" data-action="clear-filters" hidden>Limpiar filtros</button>
            </div>
        </div>

        <div class="cal-legend" data-legend aria-label="Leyenda"></div>
        <p class="count" data-cal-count></p>

        <div class="cal-view" data-cal-view></div>
    </div>

    {{-- Tarea --}}
    <div class="overlay" data-panel="task" hidden>
        <form class="panel panel-xl" data-task-form role="dialog" aria-modal="true" aria-labelledby="task-title" novalidate>
            <div class="panel-head">
                <div>
                    <h2 id="task-title" data-task-heading>Nueva tarea</h2>
                    <p class="muted small" data-task-origin></p>
                    <p class="parent-line" data-parent-line hidden>↳ Parte de: <button type="button" class="link" data-open-parent></button></p>
                </div>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <div class="editor-grid">
                <div class="stack">
                    <label class="field"><span>Título</span><input type="text" name="titulo" maxlength="200" required></label>
                    <div class="grid-2">
                        <label class="field"><span>Fecha</span><input type="date" name="fecha" required></label>
                        <label class="field"><span>Hora de inicio</span><input type="time" name="hora" step="300"></label>
                        <label class="field"><span>Termina (opcional)</span><input type="date" name="fecha_fin"></label>
                        <label class="field"><span>Hora de término</span><input type="time" name="hora_fin" step="300"></label>
                    </div>
                    <label class="check"><input type="checkbox" name="all_day"><span>Todo el día</span></label>
                    <div class="grid-2">
                        <label class="field"><span>Estado</span><select name="status"></select></label>
                        <label class="field"><span>Prioridad</span><select name="prioridad"></select></label>
                        <label class="field"><span>Etiqueta</span><select name="etiqueta"></select></label>
                        <label class="field" data-calendar-field><span>Agenda</span><select name="calendar"></select></label>
                    </div>
                    <label class="field"><span>Notas</span><textarea name="notas" rows="6" maxlength="10000"></textarea></label>
                </div>
                <div class="stack">
                    <fieldset class="stack plain">
                        <legend class="small"><strong>Responsables</strong></legend>
                        <p class="muted small">Verán la tarea en su calendario aunque no tengan acceso a tu agenda, y recibirán un aviso por correo.</p>
                        <input type="search" data-assignee-search placeholder="Buscar persona" aria-label="Buscar persona">
                        <div class="assignee-list" data-assignees></div>
                    </fieldset>
                    <fieldset class="stack plain">
                        <legend class="small"><strong>Adjuntos</strong></legend>
                        <p class="muted small" data-attach-help></p>
                        <ul class="attach-list" data-attachments></ul>
                        <label class="btn small secondary file-btn" data-attach-btn>
                            <svg class="i"><use href="#i-clip"/></svg>Adjuntar archivo
                            <input type="file" data-attach-input multiple class="sr">
                        </label>
                    </fieldset>
                    <fieldset class="stack plain" data-subtasks-box hidden>
                        <legend class="small"><strong>Subtareas</strong> <span class="muted" data-subtasks-progress></span></legend>
                        <p class="muted small" data-subtasks-hint>Tareas que surgen de esta: cada una con su fecha, responsables, notas y adjuntos.</p>
                        <ul class="subtask-list" data-subtasks></ul>
                        <button type="button" class="btn small secondary" data-action="add-subtask"><svg class="i"><use href="#i-plus"/></svg>Agregar subtarea</button>
                    </fieldset>
                </div>
            </div>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <button type="button" class="btn danger" data-action="delete-task" hidden><svg class="i"><use href="#i-trash"/></svg>Eliminar</button>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close">Cancelar</button>
                <button class="btn" type="submit" data-task-submit>Guardar</button>
            </div>
        </form>
    </div>

    {{-- Compartir --}}
    <div class="overlay" data-panel="share" hidden>
        <div class="panel" role="dialog" aria-modal="true" aria-labelledby="share-cal-title">
            <div class="panel-head">
                <h2 id="share-cal-title">Compartir mi agenda</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <h3 class="small muted">Personas con acceso</h3>
            <ul class="share-list" data-share-list></ul>
            <p class="muted small" data-share-empty>Todavía no compartes tu agenda.</p>

            <form data-share-form class="stack" novalidate>
                <h3 class="small muted">Agregar persona de la plataforma</h3>
                <div class="grid-2">
                    <label class="field"><span>Persona</span><select name="user_id" required></select></label>
                    <label class="field"><span>Permiso</span>
                        <select name="permission">
                            <option value="view">Solo ver</option>
                            <option value="edit">Ver, agregar y editar tareas</option>
                        </select>
                    </label>
                </div>
                <p class="muted small">Huella de su llave: <code data-recipient-fp>—</code></p>
                <div class="row"><button class="btn" type="submit"><svg class="i"><use href="#i-share"/></svg>Compartir</button></div>
            </form>

            <form data-invite-form class="stack invite-box" novalidate>
                <h3 class="small muted">Invitar a alguien que no está en la plataforma</h3>
                <p class="muted small">Un administrador debe aprobar la invitación. Cuando la persona active su cuenta, el acceso se completará la próxima vez que abras tu calendario.</p>
                <div class="grid-2">
                    <label class="field"><span>Nombre</span><input type="text" name="name" maxlength="120" required></label>
                    <label class="field"><span>Correo</span><input type="email" name="email" maxlength="255" required></label>
                    <label class="field"><span>Permiso</span>
                        <select name="permission">
                            <option value="view">Solo ver</option>
                            <option value="edit">Ver, agregar y editar tareas</option>
                        </select>
                    </label>
                </div>
                <div class="row"><button class="btn secondary" type="submit"><svg class="i"><use href="#i-mail"/></svg>Solicitar invitación</button></div>
            </form>
            <ul class="share-list" data-invitations></ul>
            <p class="status" role="status" aria-live="polite"></p>
        </div>
    </div>

    {{-- Mi agenda: nombre, etiquetas y resumen diario --}}
    <div class="overlay" data-panel="settings" hidden>
        <form class="panel" data-settings-form role="dialog" aria-modal="true" aria-labelledby="settings-title" novalidate>
            <div class="panel-head">
                <h2 id="settings-title">Mi agenda</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <label class="field"><span>Nombre de la agenda</span><input type="text" name="nombre" maxlength="120" required></label>
            <div>
                <h3 class="small">Etiquetas de color</h3>
                <p class="muted small">Crea tu propio lenguaje: por ejemplo, rojo para lo importante o amarillo para esta semana. Las personas con acceso a tu agenda verán las mismas etiquetas.</p>
                <div class="label-rows" data-label-rows></div>
                <button type="button" class="btn small secondary" data-action="add-label"><svg class="i"><use href="#i-plus"/></svg>Agregar etiqueta</button>
            </div>
            <label class="check"><input type="checkbox" name="digest"><span>Recibir cada mañana un resumen por correo con mis tareas del día y las atrasadas (solo horas y cantidades)</span></label>
            <div class="offline-box">
                <h3 class="small">Trabajar sin conexión</h3>
                <p class="muted small">Lleva en este dispositivo tus tareas de los próximos 7 días (y las atrasadas) con sus adjuntos, cifradas. Lo que hagas sin señal se sube solo al volver la conexión.</p>
                <button type="button" class="btn small secondary" data-action="sync-panel"><svg class="i"><use href="#i-calendar"/></svg>Usar sin conexión en este dispositivo</button>
            </div>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close">Cancelar</button>
                <button class="btn" type="submit">Guardar</button>
            </div>
        </form>
    </div>

    {{-- Sin conexión: vincular dispositivo, estado y cambios para revisar --}}
    <div class="overlay" data-panel="sync" hidden>
        <div class="panel" role="dialog" aria-modal="true" aria-labelledby="sync-title">
            <div class="panel-head">
                <h2 id="sync-title">Trabajar sin conexión</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>

            <form data-link-form class="stack" novalidate>
                <p class="muted">Vincula este dispositivo para llevar tus tareas de los próximos 7 días (y las atrasadas) con sus adjuntos. Todo queda cifrado: sin tu contraseña maestra nadie puede leerlo. La vinculación dura 30 días y puedes revocarla desde Mi perfil.</p>
                <p class="muted small">En Android, después de vincular usa "Instalar app" (o "Agregar a pantalla de inicio") en el menú de Chrome para abrirla como aplicación.</p>
                <div class="grid-2">
                    <label class="field"><span>Nombre de este dispositivo</span><input type="text" name="name" maxlength="80" required placeholder="Android de Camila"></label>
                    <label class="field"><span>Código de Google Authenticator</span><input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="10" required></label>
                </div>
                <div class="row"><button class="btn" type="submit"><svg class="i"><use href="#i-download"/></svg>Vincular y descargar mis tareas</button></div>
            </form>

            <div data-linked class="stack" hidden>
                <dl class="list-legal sync-info">
                    <dt>Dispositivo</dt><dd data-sync-device></dd>
                    <dt>Vinculado hasta</dt><dd data-sync-expires></dd>
                    <dt>Última sincronización</dt><dd data-sync-last></dd>
                    <dt>Cambios por subir</dt><dd data-sync-pending></dd>
                </dl>
                <p class="note" data-sync-result></p>
                <div data-review hidden>
                    <h3 class="small">Para revisar</h3>
                    <ul class="share-list" data-review-list></ul>
                </div>
                <div class="row">
                    <button type="button" class="btn" data-action="sync-now"><svg class="i"><use href="#i-upload"/></svg>Sincronizar ahora</button>
                    <button type="button" class="btn secondary" data-action="unlink">Desvincular este dispositivo</button>
                </div>
            </div>
            <p class="status" role="status" aria-live="polite"></p>
        </div>
    </div>

    {{-- Exportar --}}
    <div class="overlay" data-panel="export" hidden>
        <form class="panel" data-export-form role="dialog" aria-modal="true" aria-labelledby="export-cal-title" novalidate>
            <div class="panel-head">
                <h2 id="export-cal-title">Exportar tareas</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <p class="muted small">Se exportan las tareas del periodo en pantalla (<strong data-export-range></strong>) que cumplen los filtros activos: <strong data-export-count></strong>.</p>
            <fieldset class="stack plain">
                <legend class="small muted">Formato</legend>
                <label class="check"><input type="radio" name="formato" value="csv" checked><span><strong>CSV</strong> · para Excel o Google Sheets</span></label>
                <label class="check"><input type="radio" name="formato" value="txt"><span><strong>TXT</strong> · texto separado por tabulaciones</span></label>
                <label class="check"><input type="radio" name="formato" value="pdf"><span><strong>PDF</strong> · tabla para imprimir o compartir</span></label>
            </fieldset>
            <label class="check"><input type="checkbox" name="notas" checked><span>Incluir notas</span></label>
            <p class="law-note small">El archivo exportado sale del cifrado: guárdalo en un lugar seguro. La exportación queda registrada en la auditoría.</p>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close">Cancelar</button>
                <button class="btn" type="submit"><svg class="i"><use href="#i-download"/></svg>Descargar</button>
            </div>
        </form>
    </div>

    <p class="toast" data-toast role="status" aria-live="polite" hidden></p>

    <template id="share-row-template">
        <li>
            <span><strong data-f="name"></strong> <span class="muted small" data-f="email"></span></span>
            <span class="badge" data-f="permission"></span>
            <button type="button" class="link danger-text" data-act="remove"></button>
        </li>
    </template>
</section>
@endsection
