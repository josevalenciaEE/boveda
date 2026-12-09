@extends('layouts.app', ['page' => 'resources/js/pages/listas.js'])
@section('title', 'Bases de datos')

@section('topbar')
    <button type="button" class="btn small secondary" data-action="lock" title="Bloquear" hidden><svg class="i"><use href="#i-lock"/></svg><span class="btn-label">Bloquear</span></button>
@endsection

@section('content')
<section id="listas">
    <script type="application/json" id="config">@json($config)</script>

    {{-- Bloqueado --}}
    <form class="card narrow" data-state="locked" hidden novalidate>
        <h2>Bases de datos bloqueadas</h2>
        <p class="muted">Ingresa tu contraseña maestra para descifrarlas en este navegador.</p>
        <label class="field">
            <span>Contraseña maestra</span>
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button class="btn" type="submit"><svg class="i"><use href="#i-lock"/></svg>Desbloquear</button>
        <p class="status" role="status" aria-live="polite"></p>
    </form>

    <div data-state="unlocked" hidden>
        <nav class="tabs" data-list-tabs aria-label="Bases de datos">
            <a href="#" data-tab-link="lists"><svg class="i"><use href="#i-db"/></svg>Bases de datos</a>
            <a href="#buscar" data-tab-link="people"><svg class="i"><use href="#i-search"/></svg>Buscar personas</a>
            <a href="#solicitudes" data-tab-link="requests"><svg class="i"><use href="#i-shield"/></svg>Solicitudes de datos <span class="count-pill" data-requests-pill hidden></span></a>
        </nav>

        {{-- Vista: todas las listas --}}
        <div data-view="lists">
            <div class="toolbar">
                <label class="search">
                    <svg class="i"><use href="#i-search"/></svg><span class="sr">Buscar base de datos</span>
                    <input type="search" data-lists-search placeholder="Buscar base de datos">
                </label>
                <button type="button" class="btn" data-action="new-list"><svg class="i"><use href="#i-plus"/></svg>Nueva base de datos</button>
            </div>
            <p class="row" data-search-content-row hidden>
                <button type="button" class="btn small secondary" data-action="search-content"><svg class="i"><use href="#i-search"/></svg><span data-search-content-label>Buscar dentro de los registros</span></button>
            </p>
            <p class="note academia-note" data-academia-note role="status" aria-live="polite" hidden></p>
            <p class="count" data-lists-count></p>
            <div class="vault-table-wrap" data-lists-table>
                <table class="vault lists">
                    <thead><tr><th scope="col">Base de datos</th><th scope="col">Registros</th><th scope="col">Acceso</th><th scope="col">Actualizada</th></tr></thead>
                    <tbody data-lists></tbody>
                </table>
            </div>
            <div class="card empty" data-lists-empty hidden>
                <svg class="i"><use href="#i-db"/></svg>
                <h2>Aún no tienes bases de datos</h2>
                <p class="muted">Crea una para tus campañas, clientes o contactos. Solo tú y las personas con quienes la compartas podrán verla.</p>
                <button type="button" class="btn" data-action="new-list"><svg class="i"><use href="#i-plus"/></svg>Nueva base de datos</button>
            </div>
        </div>

        {{-- Vista: buscar personas en todas las bases --}}
        <div data-view="people" hidden>
            <div class="note dr-context" data-people-context hidden>
                <div>
                    <strong data-context-title></strong>
                    <p class="small" data-context-ids></p>
                    <p class="small muted">Selecciona los registros de esta persona y aplica lo que pide la solicitud. Al final, presiona <strong>Terminar mi revisión</strong>: tu resumen y una copia cifrada de sus datos (solo para administradores) quedan en la solicitud.</p>
                </div>
                <div class="row">
                    <button type="button" class="btn" data-action="finish-review"><svg class="i"><use href="#i-check"/></svg>Terminar mi revisión</button>
                    <button type="button" class="link" data-action="leave-context">Salir sin terminar</button>
                </div>
            </div>
            <form class="toolbar" data-people-form role="search">
                <label class="search">
                    <svg class="i"><use href="#i-search"/></svg><span class="sr">Correo, RUT, teléfono o nombre</span>
                    <input type="search" name="q" placeholder="Correo, RUT, teléfono o nombre" autocomplete="off" required minlength="3">
                </label>
                <button class="btn" type="submit"><svg class="i"><use href="#i-search"/></svg>Buscar en mis bases</button>
            </form>
            <p class="muted small">La búsqueda se hace en este navegador, sobre todas las bases a las que tienes acceso (propias y compartidas). El servidor no ve lo que buscas ni lo que encuentras.</p>
            <p class="count" data-people-status role="status" aria-live="polite"></p>
            <div class="bulk-bar" data-people-bulk hidden>
                <strong data-people-count></strong>
                <button type="button" class="btn small secondary" data-action="people-rectify"><svg class="i"><use href="#i-edit"/></svg>Rectificar…</button>
                <button type="button" class="btn small secondary" data-action="people-export"><svg class="i"><use href="#i-download"/></svg>Exportar copia</button>
                <button type="button" class="btn small danger" data-action="people-delete"><svg class="i"><use href="#i-trash"/></svg>Eliminar</button>
                <button type="button" class="link" data-action="people-clear">Quitar selección</button>
            </div>
            <div class="dr-results" data-people-results></div>
        </div>

        {{-- Vista: solicitudes de derechos del titular --}}
        <div data-view="requests" hidden>
            <section class="card" data-my-requests>
                <h2>Mis revisiones pendientes</h2>
                <p class="muted small">Cuando alguien pide acceder, corregir o eliminar sus datos (Ley 21.719), cada persona del equipo revisa las bases a las que tiene acceso: como van cifradas, nadie más puede hacerlo por ti.</p>
                <ul class="dr-list" data-my-requests-list></ul>
                <p class="muted" data-my-requests-empty hidden>No tienes revisiones pendientes.</p>
            </section>

            <section class="card" data-admin-requests hidden>
                <div class="section-row dr-head">
                    <h2>Todas las solicitudes</h2>
                    <button type="button" class="btn" data-action="new-request"><svg class="i"><use href="#i-plus"/></svg>Registrar solicitud</button>
                </div>
                <div class="table-wrap">
                    <table class="users dr-table">
                        <thead><tr><th scope="col">Folio</th><th scope="col">Tipo</th><th scope="col">Titular</th><th scope="col">Plazo</th><th scope="col">Revisiones</th><th scope="col"><span class="sr">Acciones</span></th></tr></thead>
                        <tbody data-requests-rows></tbody>
                    </table>
                </div>
                <p class="muted" data-requests-empty hidden>Aún no hay solicitudes registradas.</p>
            </section>
        </div>

        {{-- Vista: una lista --}}
        <div data-view="list" hidden>
            <a href="#" class="back-link" data-action="back"><svg class="i"><use href="#i-back"/></svg>Bases de datos</a>
            <header class="list-head">
                <div class="list-title">
                    <h2 data-list-name></h2>
                    <span class="badge" data-list-badge hidden></span>
                </div>
                <p class="muted" data-list-desc></p>
                <dl class="list-legal" data-list-legal hidden></dl>
                <p class="flash error" data-retention-warning hidden></p>
            </header>
            <div class="row list-actions">
                <button type="button" class="btn" data-action="new-record" data-needs="edit"><svg class="i"><use href="#i-plus"/></svg>Agregar registro</button>
                <button type="button" class="btn secondary" data-action="import" data-needs="edit"><svg class="i"><use href="#i-upload"/></svg>Importar</button>
                <button type="button" class="btn secondary" data-action="export"><svg class="i"><use href="#i-download"/></svg>Exportar</button>
                <button type="button" class="btn secondary" data-action="edit-list" data-needs="edit"><svg class="i"><use href="#i-columns"/></svg>Campos y datos</button>
                <button type="button" class="btn secondary" data-action="share-list" data-needs="owner"><svg class="i"><use href="#i-share"/></svg>Compartir</button>
                <button type="button" class="btn danger" data-action="delete-list" data-needs="owner"><svg class="i"><use href="#i-trash"/></svg><span class="btn-label">Eliminar</span></button>
            </div>

            <div class="toolbar">
                <label class="search">
                    <svg class="i"><use href="#i-search"/></svg><span class="sr">Buscar registros</span>
                    <input type="search" data-records-search placeholder="Buscar en todos los campos">
                </label>
            </div>
            <div class="bulk-bar" data-bulk hidden>
                <strong data-bulk-count></strong>
                <button type="button" class="btn small secondary" data-action="bulk-export"><svg class="i"><use href="#i-download"/></svg>Exportar</button>
                <button type="button" class="btn small secondary" data-action="bulk-move" data-needs="edit"><svg class="i"><use href="#i-move"/></svg>Mover a…</button>
                <button type="button" class="btn small danger" data-action="bulk-delete" data-needs="edit"><svg class="i"><use href="#i-trash"/></svg>Eliminar</button>
                <button type="button" class="link" data-action="bulk-clear">Quitar selección</button>
            </div>
            <p class="count" data-records-count></p>

            <div class="records-wrap" data-records-table>
                <table class="records">
                    <thead><tr data-records-head></tr></thead>
                    <tbody data-records></tbody>
                </table>
            </div>
            <div class="row more-row"><button type="button" class="btn secondary" data-action="more-records" hidden>Mostrar más registros</button></div>
            <div class="card empty" data-records-empty hidden>
                <svg class="i"><use href="#i-db"/></svg>
                <h2>Esta base de datos está vacía</h2>
                <p class="muted">Agrega registros uno a uno, pega datos desde Excel o sube un archivo CSV o Excel.</p>
            </div>
        </div>
    </div>

    {{-- Ficha de la lista: datos, base legal y campos --}}
    <div class="overlay" data-panel="list-editor" hidden>
        <form class="panel panel-xl" data-list-form role="dialog" aria-modal="true" aria-labelledby="list-editor-title" novalidate>
            <div class="panel-head">
                <h2 id="list-editor-title" data-list-editor-title>Nueva base de datos</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <div class="editor-grid">
                <div class="stack">
                    <label class="field"><span>Nombre</span><input type="text" name="nombre" maxlength="120" required placeholder="Clientes premium, Campaña redes sociales…"></label>
                    <label class="field"><span>Descripción</span><textarea name="descripcion" rows="3" maxlength="2000"></textarea></label>
                    <fieldset class="stack law-fieldset">
                        <legend>Datos para la Ley 21.719 (opcional)</legend>
                        <label class="field"><span>Origen de los datos</span><input type="text" name="origen" maxlength="300" placeholder="Formulario web, feria, base comprada a…"></label>
                        <label class="field"><span>Finalidad</span><input type="text" name="finalidad" maxlength="300" placeholder="Enviar información comercial de…"></label>
                        <label class="field"><span>Base de licitud</span><select name="base_licitud" data-legal-bases></select></label>
                        <label class="field"><span>Conservar hasta</span><input type="date" name="conservar_hasta"><small>Al llegar la fecha verás un aviso para revisar o eliminar la base.</small></label>
                    </fieldset>
                </div>
                <div class="stack">
                    <div>
                        <h3 class="small">Campos estándar</h3>
                        <p class="muted small">Elige los que usarás. "Comentarios" siempre va al final.</p>
                        <div class="std-fields" data-std-fields></div>
                    </div>
                    <div>
                        <h3 class="small">Campos personalizados</h3>
                        <div class="custom-fields" data-custom-fields></div>
                        <button type="button" class="btn small secondary" data-action="add-field"><svg class="i"><use href="#i-plus"/></svg>Agregar campo</button>
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close">Cancelar</button>
                <button class="btn" type="submit">Guardar</button>
            </div>
        </form>
    </div>

    {{-- Registro --}}
    <div class="overlay" data-panel="record-editor" hidden>
        <form class="panel panel-xl" data-record-form role="dialog" aria-modal="true" aria-labelledby="record-title" novalidate>
            <div class="panel-head">
                <h2 id="record-title" data-record-title>Nuevo registro</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <div class="record-grid" data-record-fields></div>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <button type="button" class="btn danger" data-action="delete-record" hidden><svg class="i"><use href="#i-trash"/></svg>Eliminar</button>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close">Cancelar</button>
                <button class="btn secondary" type="submit" data-and-new>Guardar y agregar otro</button>
                <button class="btn" type="submit">Guardar</button>
            </div>
        </form>
    </div>

    {{-- Importar --}}
    <div class="overlay" data-panel="import" hidden>
        <div class="panel panel-xl" role="dialog" aria-modal="true" aria-labelledby="import-title">
            <div class="panel-head">
                <h2 id="import-title">Importar registros</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>

            <div data-import-step="source" class="stack">
                <div class="seg-tabs" role="tablist">
                    <button type="button" role="tab" aria-selected="true" data-import-tab="paste">Pegar datos</button>
                    <button type="button" role="tab" aria-selected="false" data-import-tab="file">Subir archivo</button>
                </div>
                <div data-import-pane="paste" class="stack">
                    <p class="muted small">Copia celdas desde Excel o Google Sheets (incluye la fila de títulos si la tienes) y pégalas aquí. También sirve texto separado por comas, punto y coma o tabulaciones.</p>
                    <textarea data-paste rows="12" spellcheck="false" placeholder="Nombre&#9;Correo&#9;Teléfono&#10;Ana Pérez&#9;ana@empresa.cl&#9;+56 9 1234 5678"></textarea>
                </div>
                <div data-import-pane="file" class="stack" hidden>
                    <p class="muted small">Archivos .csv, .txt (separados por comas, punto y coma o tabulaciones) o Excel .xlsx (se lee la primera hoja). El archivo se procesa en este navegador y no se envía al servidor sin cifrar.</p>
                    <input type="file" data-file accept=".csv,.txt,.tsv,.xlsx,text/csv,text/plain,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet">
                </div>
                <div class="row"><button type="button" class="btn" data-action="analyze">Revisar datos</button></div>
            </div>

            <div data-import-step="map" class="stack" hidden>
                <label class="check"><input type="checkbox" data-has-header checked><span>La primera fila contiene los títulos de las columnas</span></label>
                <p class="muted small">Indica a qué campo corresponde cada columna. Las que no reconozcamos puedes ignorarlas o crearlas como campo nuevo.</p>
                <div class="map-wrap"><table class="map"><thead><tr><th>Columna</th><th>Ejemplos</th><th>Guardar como</th></tr></thead><tbody data-map></tbody></table></div>
                <div class="grid-2">
                    <label class="field"><span>Si un registro ya existe (mismo correo o RUT)</span>
                        <select data-dupes>
                            <option value="skip">Omitirlo</option>
                            <option value="update">Actualizarlo con los datos nuevos</option>
                            <option value="add">Agregarlo de todas formas</option>
                        </select>
                    </label>
                    <p class="note" data-import-summary></p>
                </div>
            </div>

            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <span class="spacer"></span>
                <button type="button" class="btn secondary" data-action="import-back" hidden>Volver</button>
                <button type="button" class="btn secondary" data-action="close">Cancelar</button>
                <button type="button" class="btn" data-action="do-import" hidden><svg class="i"><use href="#i-upload"/></svg>Importar</button>
            </div>
        </div>
    </div>

    {{-- Exportar --}}
    <div class="overlay" data-panel="export" hidden>
        <form class="panel" data-export-form role="dialog" aria-modal="true" aria-labelledby="export-title" novalidate>
            <div class="panel-head">
                <h2 id="export-title">Exportar</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <fieldset class="stack plain">
                <legend class="small muted">Formato</legend>
                <label class="check"><input type="radio" name="formato" value="csv" checked><span><strong>CSV</strong> · para Excel, Google Sheets o un CRM</span></label>
                <label class="check"><input type="radio" name="formato" value="txt"><span><strong>TXT</strong> · texto separado por tabulaciones</span></label>
                <label class="check"><input type="radio" name="formato" value="pdf"><span><strong>PDF</strong> · tabla para imprimir o compartir</span></label>
            </fieldset>
            <fieldset class="stack plain">
                <legend class="small muted">Registros</legend>
                <label class="check"><input type="radio" name="alcance" value="todos" checked><span>Todos <span data-scope-count="todos"></span></span></label>
                <label class="check"><input type="radio" name="alcance" value="filtrados"><span>Solo los de la búsqueda actual <span data-scope-count="filtrados"></span></span></label>
                <label class="check"><input type="radio" name="alcance" value="seleccionados"><span>Solo los seleccionados <span data-scope-count="seleccionados"></span></span></label>
            </fieldset>
            <fieldset class="stack plain">
                <legend class="small muted">Columnas</legend>
                <div class="std-fields" data-export-columns></div>
            </fieldset>
            <p class="law-note small">El archivo exportado sale del cifrado: guárdalo en un lugar seguro y elimínalo cuando ya no lo necesites. La exportación queda registrada en la auditoría.</p>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close">Cancelar</button>
                <button class="btn" type="submit"><svg class="i"><use href="#i-download"/></svg>Descargar</button>
            </div>
        </form>
    </div>

    {{-- Mover registros --}}
    <div class="overlay" data-panel="move" hidden>
        <form class="panel" data-move-form role="dialog" aria-modal="true" aria-labelledby="move-title" novalidate>
            <div class="panel-head">
                <h2 id="move-title">Mover registros</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <label class="field"><span>Mover a la base de datos</span><select name="target" required></select></label>
            <p class="muted small">Los campos que no existan en la base de destino se agregarán como campos personalizados.</p>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close">Cancelar</button>
                <button class="btn" type="submit"><svg class="i"><use href="#i-move"/></svg>Mover</button>
            </div>
        </form>
    </div>

    {{-- Compartir --}}
    <div class="overlay" data-panel="share" hidden>
        <div class="panel" role="dialog" aria-modal="true" aria-labelledby="share-list-title">
            <div class="panel-head">
                <h2 id="share-list-title">Compartir «<span data-share-title></span>»</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <h3 class="small muted">Personas con acceso</h3>
            <ul class="share-list" data-share-list></ul>
            <p class="muted small" data-share-empty>Todavía no la compartes con nadie.</p>
            <form data-share-form class="stack" novalidate>
                <h3 class="small muted">Agregar persona</h3>
                <label class="field"><span>Persona</span><select name="user_id" required></select></label>
                <label class="field"><span>Permiso</span>
                    <select name="permission">
                        <option value="view">Solo ver y exportar</option>
                        <option value="edit">Ver, agregar, editar y eliminar registros</option>
                    </select>
                </label>
                <p class="muted small">Huella de su llave: <code data-recipient-fp>—</code></p>
                <div class="row"><button class="btn" type="submit"><svg class="i"><use href="#i-share"/></svg>Compartir</button></div>
            </form>
            <p class="status" role="status" aria-live="polite"></p>
        </div>
    </div>

    {{-- Rectificar en varias bases --}}
    <div class="overlay" data-panel="rectify" hidden>
        <form class="panel" data-rectify-form role="dialog" aria-modal="true" aria-labelledby="rectify-title" novalidate>
            <div class="panel-head">
                <h2 id="rectify-title">Rectificar datos</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <div class="stack">
                <p class="muted small" data-rectify-scope></p>
                <label class="field"><span>Campo</span><select name="campo" required></select></label>
                <label class="field"><span>Nuevo valor</span><input type="text" name="valor" maxlength="2000"></label>
                <label class="check"><input type="checkbox" name="vaciar"><span>Dejar el campo vacío</span></label>
            </div>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close">Cancelar</button>
                <button class="btn" type="submit">Aplicar en todas</button>
            </div>
        </form>
    </div>

    {{-- Registrar solicitud (administradores) --}}
    <div class="overlay" data-panel="request-new" hidden>
        <form class="panel" data-request-form role="dialog" aria-modal="true" aria-labelledby="request-new-title" novalidate>
            <div class="panel-head">
                <h2 id="request-new-title">Registrar solicitud de derechos</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <div class="stack">
                <div class="grid-2">
                    <label class="field"><span>Tipo</span><select name="tipo" required data-request-types></select></label>
                    <label class="field"><span>Recibida el</span><input type="date" name="recibida_el" required></label>
                </div>
                <label class="field"><span>Nombre del titular (opcional)</span><input type="text" name="nombre" maxlength="120"></label>
                <div class="grid-2">
                    <label class="field"><span>Correo</span><input type="email" name="correo" maxlength="190"></label>
                    <label class="field"><span>RUT</span><input type="text" name="rut" maxlength="20"></label>
                </div>
                <div class="grid-2">
                    <label class="field"><span>Teléfono</span><input type="tel" name="telefono" maxlength="30"></label>
                    <label class="field"><span>Canal</span><select name="canal" required data-request-channels></select></label>
                </div>
                <label class="field"><span>Notas (opcional)</span><textarea name="notas" rows="3" maxlength="2000" placeholder="Cómo se verificó la identidad, qué pide exactamente…"></textarea></label>
                <p class="muted small">Indica al menos correo, RUT o teléfono. Al registrarla se avisa por correo a cada persona con el módulo Bases de datos (sin incluir los datos del titular) y el plazo legal se calcula solo.</p>
            </div>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close">Cancelar</button>
                <button class="btn" type="submit">Registrar y avisar al equipo</button>
            </div>
        </form>
    </div>

    {{-- Prorrogar o cerrar (administradores) --}}
    <div class="overlay" data-panel="request-action" hidden>
        <form class="panel" data-request-action-form role="dialog" aria-modal="true" aria-labelledby="request-action-title" novalidate>
            <div class="panel-head">
                <h2 id="request-action-title" data-request-action-title></h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <div class="stack">
                <p class="muted small" data-request-action-help></p>
                <label class="field"><span data-request-action-label></span><textarea name="texto" rows="5" maxlength="3000" required minlength="10"></textarea></label>
            </div>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close">Cancelar</button>
                <button class="btn" type="submit" data-request-action-submit></button>
            </div>
        </form>
    </div>

    <p class="toast" data-toast role="status" aria-live="polite" hidden></p>

    <template id="share-row-template">
        <li>
            <span><strong data-f="name"></strong> <span class="muted small" data-f="email"></span></span>
            <span class="badge" data-f="permission"></span>
            <button type="button" class="link danger-text" data-act="revoke">Quitar acceso</button>
        </li>
    </template>
</section>
@endsection
