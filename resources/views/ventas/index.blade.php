@extends('layouts.app', ['page' => 'resources/js/pages/ventas.js'])
@section('title', 'Ventas')

@section('topbar')
    <button type="button" class="btn small secondary" data-action="alerts" title="Avisos por correo" hidden><svg class="i"><use href="#i-bell"/></svg><span class="btn-label">Avisos por correo</span></button>
    <button type="button" class="btn small secondary" data-action="lock" title="Bloquear" hidden><svg class="i"><use href="#i-lock"/></svg><span class="btn-label">Bloquear</span></button>
@endsection

@section('content')
<section id="ventas">
    <script type="application/json" id="config">@json($config)</script>

    {{-- Bloqueado --}}
    <form class="card narrow" data-state="locked" hidden novalidate>
        <h2>Ventas bloqueado</h2>
        <p class="muted">Los datos de tus prospectos están cifrados. Ingresa tu contraseña maestra para abrirlos en este navegador.</p>
        <label class="field">
            <span>Contraseña maestra</span>
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button class="btn" type="submit"><svg class="i"><use href="#i-lock"/></svg>Desbloquear</button>
        <p class="status" role="status" aria-live="polite"></p>
    </form>

    <div data-state="unlocked" hidden>
        <nav class="tabs" aria-label="Ventas">
            <a href="#" data-tab-link="board"><svg class="i"><use href="#i-board"/></svg>Tablero</a>
            <a href="#lista" data-tab-link="table"><svg class="i"><use href="#i-db"/></svg>Lista</a>
            <a href="#cotizaciones" data-tab-link="quotes"><svg class="i"><use href="#i-quote"/></svg>Cotizaciones <span class="count-pill" data-quotes-pill hidden></span></a>
            <a href="#seguimientos" data-tab-link="followups"><svg class="i"><use href="#i-mail"/></svg>Seguimientos <span class="count-pill" data-followups-pill hidden></span></a>
            <a href="#reportes" data-tab-link="reports"><svg class="i"><use href="#i-chart"/></svg>Reportes</a>
            <a href="#catalogo" data-tab-link="catalog" hidden><svg class="i"><use href="#i-tag"/></svg>Catálogo</a>
            <a href="#bandeja" data-tab-link="inbox" hidden><svg class="i"><use href="#i-inbox"/></svg>Bandeja de entrada <span class="count-pill" data-inbox-pill hidden></span></a>
            <a href="#organizacion" data-tab-link="org" hidden><svg class="i"><use href="#i-key"/></svg>Llave de la organización</a>
        </nav>

        <p class="note" data-setup-note hidden></p>

        <div data-view="pipeline">
            <dl class="funnel" data-funnel aria-label="Resumen del embudo">
                <div><dt>Abiertos</dt><dd data-sum="abiertos">0</dd></div>
                <div><dt>En curso</dt><dd data-sum="monto">—</dd></div>
                <div><dt>Seguimientos vencidos</dt><dd data-sum="vencidos">0</dd></div>
                <div><dt>Ganados</dt><dd data-sum="ganados">0</dd></div>
                <div><dt>Tasa de cierre</dt><dd data-sum="tasa">—</dd></div>
            </dl>

            <div class="toolbar sales-toolbar">
                <label class="search">
                    <svg class="i"><use href="#i-search"/></svg><span class="sr">Buscar prospecto</span>
                    <input type="search" data-filter="q" placeholder="Buscar por nombre, institución, correo…">
                </label>
                <label class="field inline" data-vendor-filter hidden><span class="sr">Vendedor</span><select data-filter="vendedor"><option value="">Todo el equipo</option></select></label>
                <label class="field inline"><span class="sr">Temperatura</span><select data-filter="temperatura"><option value="">Cualquier temperatura</option></select></label>
                <label class="field inline"><span class="sr">Origen</span><select data-filter="origen"><option value="">Cualquier origen</option></select></label>
                <label class="field inline"><span class="sr">Seguimiento</span>
                    <select data-filter="seguimiento">
                        <option value="">Cualquier seguimiento</option>
                        <option value="vencidos">Seguimiento vencido</option>
                        <option value="hoy">Seguimiento hoy</option>
                        <option value="sin">Sin seguimiento</option>
                    </select>
                </label>
                <button type="button" class="btn" data-action="new-lead"><svg class="i"><use href="#i-plus"/></svg>Nuevo prospecto</button>
            </div>
            <p class="count" data-count></p>

            <div data-view="board">
                <div class="board" data-board></div>
                <p class="muted small">Arrastra una tarjeta a otra columna para cambiar su etapa, o ábrela y elige la etapa en la ficha.</p>
            </div>

            <div data-view="table" hidden>
                <div class="vault-table-wrap">
                    <table class="vault sales-table">
                        <thead><tr><th scope="col">Prospecto</th><th scope="col">Etapa</th><th scope="col">Temperatura</th><th scope="col">Monto</th><th scope="col">Próximo seguimiento</th><th scope="col" data-col-vendor hidden>Vendedor</th><th scope="col">Origen</th></tr></thead>
                        <tbody data-rows></tbody>
                    </table>
                </div>
            </div>

            <div class="card empty" data-empty hidden>
                <svg class="i"><use href="#i-sales"/></svg>
                <h2>Aún no hay prospectos</h2>
                <p class="muted">Agrega el primero con "Nuevo prospecto", o importa tu lista actual en Bases de datos, dentro de tu base Leads: aparecerá aquí en la etapa Nuevo.</p>
                <button type="button" class="btn" data-action="new-lead"><svg class="i"><use href="#i-plus"/></svg>Nuevo prospecto</button>
            </div>
        </div>

        {{-- Cotizaciones de los prospectos visibles --}}
        <div data-view="quotes" hidden>
            <div class="toolbar">
                <label class="field inline"><span class="sr">Estado</span><select data-quotes-filter="estado"><option value="">Todos los estados</option></select></label>
                <label class="field inline" data-quotes-vendor hidden><span class="sr">Vendedor</span><select data-quotes-filter="vendedor"><option value="">Todo el equipo</option></select></label>
                <p class="muted small">Las cotizaciones se crean desde la ficha de cada prospecto.</p>
            </div>
            <div class="vault-table-wrap" data-quotes-table>
                <table class="vault quotes-table">
                    <thead><tr><th scope="col">Folio</th><th scope="col">Prospecto</th><th scope="col">Estado</th><th scope="col">Total</th><th scope="col">Descuento</th><th scope="col">Válida hasta</th><th scope="col" data-quotes-col-vendor hidden>Vendedor</th></tr></thead>
                    <tbody data-quotes-rows></tbody>
                </table>
            </div>
            <div class="card empty" data-quotes-empty hidden>
                <svg class="i"><use href="#i-quote"/></svg>
                <h2>Aún no hay cotizaciones</h2>
                <p class="muted">Abre un prospecto y usa "Nueva cotización".</p>
            </div>
        </div>

        {{-- Reportes --}}
        <div data-view="reports" hidden>
            <form class="toolbar" data-reports-form novalidate>
                <label class="field inline"><span>Desde</span><input type="date" name="desde"></label>
                <label class="field inline"><span>Hasta</span><input type="date" name="hasta"></label>
                <label class="field inline" data-reports-vendor hidden><span>Vendedor</span><select name="vendedor"><option value="">Todo el equipo</option></select></label>
                <button class="btn" type="submit">Ver</button>
                <button class="btn secondary" type="button" data-action="reports-csv">Descargar CSV</button>
            </form>
            <p class="status" role="status" aria-live="polite" data-reports-status></p>
            <div data-reports></div>
        </div>

        {{-- Catálogo de productos (supervisores) --}}
        <div data-view="catalog" hidden>
            <div class="toolbar">
                <button type="button" class="btn" data-action="product-new"><svg class="i"><use href="#i-plus"/></svg>Nuevo producto</button>
                <button type="button" class="btn secondary" data-action="catalog-paste">Pegar desde Excel</button>
                <p class="muted small">Precios sin impuesto. Cambiar un precio no altera las cotizaciones ya creadas.</p>
            </div>
            <div class="vault-table-wrap" data-catalog-table>
                <table class="vault catalog-table">
                    <thead><tr><th scope="col">Código</th><th scope="col">Producto</th><th scope="col">Unidad</th><th scope="col" data-catalog-prices>Precios</th><th scope="col">Ficha técnica</th><th scope="col">Estado</th><th scope="col"><span class="sr">Acciones</span></th></tr></thead>
                    <tbody data-catalog-rows></tbody>
                </table>
            </div>
            <div class="card empty" data-catalog-empty hidden>
                <svg class="i"><use href="#i-tag"/></svg>
                <h2>El catálogo está vacío</h2>
                <p class="muted">Agrega productos uno a uno o pega una tabla desde Excel con las columnas Código, Nombre, Descripción, Unidad y una columna por moneda (CLP, USD…).</p>
            </div>
            <form class="card stack" data-catalog-paste-form hidden novalidate>
                <h2>Pegar catálogo desde Excel</h2>
                <p class="muted small">Copia las celdas incluyendo la fila de títulos: <strong>Código, Nombre, Descripción, Unidad</strong>, una columna por moneda (<span data-catalog-currencies></span>) y, si quieres, <strong>Ficha técnica</strong> con la dirección https de cada una. Si un código ya existe, se actualiza (sin la columna Ficha técnica, se conservan las fichas que ya tenía).</p>
                <textarea name="tabla" rows="10" spellcheck="false"></textarea>
                <div class="row"><button class="btn" type="submit">Revisar e importar</button><button class="btn secondary" type="button" data-action="catalog-paste-cancel">Cancelar</button></div>
                <p class="status" role="status" aria-live="polite"></p>
            </form>
        </div>

        {{-- Seguimientos automáticos al cliente --}}
        <div data-view="followups" hidden>
            <p class="muted" data-followups-intro></p>
            <section class="stack">
                <h2 class="small">Por enviar</h2>
                <div class="vault-table-wrap" data-fu-queue-table hidden>
                    <table class="vault followups-table">
                        <thead><tr><th scope="col">Sale</th><th scope="col">Prospecto</th><th scope="col">Correo</th><th scope="col" data-fu-vendor-col>Vendedor</th><th scope="col"><span class="sr">Acciones</span></th></tr></thead>
                        <tbody data-fu-queue></tbody>
                    </table>
                </div>
                <p class="note" data-fu-queue-empty>No hay correos en la cola. Cada día hábil a las 07:30 se arma la de ese día; aparecen aquí y en tu resumen diario.</p>
            </section>
            <section class="stack">
                <h2 class="small">Plantillas</h2>
                <p class="muted small" data-fu-vars></p>
                <div class="fu-templates" data-fu-templates><p class="muted">Cargando…</p></div>
            </section>
            <section class="stack">
                <h2 class="small">Últimos 60 días</h2>
                <div class="vault-table-wrap" data-fu-history-table hidden>
                    <table class="vault followups-table">
                        <thead><tr><th scope="col">Fecha</th><th scope="col">Prospecto</th><th scope="col">Correo</th><th scope="col">Estado</th><th scope="col"><span class="sr">Acciones</span></th></tr></thead>
                        <tbody data-fu-history></tbody>
                    </table>
                </div>
                <p class="muted small" data-fu-history-empty>Aún no hay envíos.</p>
            </section>
        </div>

        {{-- Bandeja de entrada: prospectos de los sitios web (supervisores) --}}
        <div data-view="inbox" hidden>
            <p class="muted">Prospectos que llegaron desde los formularios de los sitios web. Llegan cifrados para los supervisores: elige a quién asignar cada uno (se vuelve a cifrar para su base Leads) o descártalo si es spam.</p>
            <div class="vault-table-wrap" data-inbox-table hidden>
                <table class="vault inbox-table">
                    <thead><tr><th scope="col">Recibido</th><th scope="col">Persona</th><th scope="col">Contacto preferido</th><th scope="col">Mensaje</th><th scope="col">Asignar a</th><th scope="col"><span class="sr">Acciones</span></th></tr></thead>
                    <tbody data-inbox-rows></tbody>
                </table>
            </div>
            <div class="card empty" data-inbox-empty>
                <svg class="i"><use href="#i-inbox"/></svg>
                <h2>No hay prospectos esperando</h2>
                <p class="muted">Cuando alguien complete el formulario de uno de los sitios web, aparecerá aquí y recibirás un correo.</p>
            </div>
        </div>

        {{-- Llave de la organización (administradores custodios) --}}
        <div data-view="org" hidden>
            <div class="card">
                <h2>Reasignar con la llave de la organización</h2>
                <p class="muted">Úsala cuando un vendedor deja la empresa o no puede entrar, y no hay un supervisor disponible. Se abre la base Leads de esa persona en este navegador, se vuelve a cifrar cada ficha para la persona de destino y queda registrado en Auditoría con aviso por correo al equipo.</p>
                <button type="button" class="btn" data-action="org-open"><svg class="i"><use href="#i-key"/></svg>Abrir con la llave de la organización</button>
                <p class="status" role="status" aria-live="polite" data-org-status></p>
            </div>
            <div class="vault-table-wrap" data-org-table hidden>
                <table class="vault">
                    <thead><tr><th scope="col">Base Leads de</th><th scope="col">Prospectos</th><th scope="col">Pasar todos a</th><th scope="col"><span class="sr">Acción</span></th></tr></thead>
                    <tbody data-org-rows></tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- Ficha del prospecto --}}
    <div class="overlay" data-panel="lead" hidden>
        <form class="panel panel-xl" data-lead-form role="dialog" aria-modal="true" aria-labelledby="lead-title" novalidate>
            <div class="panel-head">
                <h2 id="lead-title" data-lead-title>Nuevo prospecto</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <div class="lead-grid">
                <section class="stack" aria-labelledby="lead-data-title">
                    <h3 id="lead-data-title" class="small">Datos del prospecto <span class="muted">· cifrados, solo los ven el vendedor y los supervisores</span></h3>
                    <div class="record-grid" data-lead-fields></div>
                </section>
                <section class="stack sales-side" aria-labelledby="lead-sales-title">
                    <h3 id="lead-sales-title" class="small">Seguimiento comercial</h3>
                    <label class="field" data-owner-field hidden><span>Asignado a</span><select name="vendedor"></select><small data-owner-hint></small></label>
                    <div class="two">
                        <label class="field"><span>Etapa</span><select name="etapa"></select></label>
                        <label class="field"><span>Temperatura</span><select name="temperatura"><option value="">Sin definir</option></select></label>
                    </div>
                    <label class="field" data-lost-field hidden><span>Motivo de la pérdida</span><select name="motivo_perdida"><option value="">Elegir…</option></select></label>
                    <div class="two">
                        <label class="field"><span>Monto estimado</span><input type="number" name="monto_estimado" min="0" step="any" inputmode="decimal"></label>
                        <label class="field"><span>Moneda</span><select name="moneda"></select></label>
                    </div>
                    <div class="two">
                        <label class="field"><span>País</span><select name="pais"><option value="">Sin definir</option></select></label>
                        <label class="field"><span>Origen</span><select name="origen"></select></label>
                    </div>
                    <label class="field"><span>Puntaje (0 a 100)</span>
                        <span class="row tight"><input type="number" name="puntaje" min="0" max="100" step="1" inputmode="numeric"><button type="button" class="btn small secondary" data-action="suggest-score">Sugerir</button></span>
                    </label>
                    <div class="two">
                        <label class="field"><span>Próximo seguimiento</span><input type="date" name="proximo_seguimiento"></label>
                        <label class="field"><span>Último contacto</span>
                            <span class="row tight"><input type="date" name="ultimo_contacto"><button type="button" class="btn small secondary" data-action="contacted-today">Hoy</button></span>
                        </label>
                    </div>
                    <label class="check" data-calendar-check hidden><input type="checkbox" name="crear_tarea" checked> Crear el seguimiento como tarea en mi Calendario</label>

                    <fieldset class="stack law-fieldset">
                        <legend>Cómo quiere ser contactado</legend>
                        <label class="field"><span>Canal elegido por el cliente</span><select name="contacto_canal"><option value="">Aún no lo indica</option></select></label>
                        <label class="field" data-contact-datum hidden><span data-contact-label>Dato de contacto</span><input type="text" name="contacto_dato" maxlength="160" autocomplete="off"><small>Solo este dato queda legible para el servidor, cifrado, para enviar los seguimientos automáticos.</small></label>
                        <label class="check" data-contact-consent hidden><input type="checkbox" name="contacto_consentimiento"> El cliente aceptó ser contactado por este canal</label>
                        <p class="muted small" data-consent-info></p>
                        <label class="check" data-pause-check hidden><input type="checkbox" name="seguimiento_pausado"> Pausar los correos automáticos a este prospecto</label>
                        <ul class="quote-mini" data-lead-followups hidden></ul>
                    </fieldset>

                    <section class="stack" data-lead-quotes hidden aria-labelledby="lead-quotes-title">
                        <div class="row spread"><h3 id="lead-quotes-title" class="small">Cotizaciones</h3><button type="button" class="btn small secondary" data-action="quote-new"><svg class="i"><use href="#i-plus"/></svg>Nueva cotización</button></div>
                        <ul class="quote-mini" data-lead-quotes-list></ul>
                    </section>
                </section>
            </div>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <button type="button" class="btn danger" data-action="delete-lead" hidden><svg class="i"><use href="#i-trash"/></svg>Eliminar</button>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close">Cancelar</button>
                <button class="btn" type="submit"><svg class="i"><use href="#i-check"/></svg>Guardar</button>
            </div>
        </form>
    </div>

    {{-- Cotización --}}
    <div class="overlay" data-panel="quote" hidden>
        <form class="panel panel-xl" data-quote-form role="dialog" aria-modal="true" aria-labelledby="quote-title" novalidate>
            <div class="panel-head">
                <h2 id="quote-title"><span data-quote-title>Nueva cotización</span> <span class="badge" data-quote-state></span></h2>
                <button type="button" class="icon-btn" data-action="quote-close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <p class="note" data-quote-note hidden></p>
            <div class="quote-head">
                <label class="field"><span>Moneda</span><select name="moneda"></select></label>
                <label class="field"><span>Válida hasta</span><input type="date" name="valida_hasta"></label>
                <label class="field"><span>Atte. Sr(a)</span><input type="text" name="atencion" maxlength="120"></label>
                <label class="field"><span>Agendamiento</span><input type="date" name="agendamiento"></label>
                <label class="check"><input type="checkbox" name="exento"> <span>Exento de impuesto</span></label>
            </div>

            <h3 class="small">Productos</h3>
            <div class="vault-table-wrap">
                <table class="vault quote-items">
                    <thead><tr><th scope="col">Código</th><th scope="col">Descripción</th><th scope="col">Cantidad</th><th scope="col">Precio unitario</th><th scope="col">Desc. %</th><th scope="col">Total</th><th scope="col"><span class="sr">Quitar</span></th></tr></thead>
                    <tbody data-quote-items></tbody>
                </table>
            </div>
            <div class="row" data-quote-add>
                <label class="field inline"><span class="sr">Producto del catálogo</span><select data-quote-product><option value="">Agregar del catálogo…</option></select></label>
                <button type="button" class="btn small secondary" data-action="quote-add-free"><svg class="i"><use href="#i-plus"/></svg>Línea libre</button>
            </div>

            <div class="quote-bottom">
                <div class="stack">
                    <label class="field"><span>Observaciones</span><textarea name="observaciones" rows="5" maxlength="3000"></textarea></label>
                    <div class="two">
                        <fieldset class="stack law-fieldset">
                            <legend>Datos de facturación</legend>
                            <label class="field"><span>Razón social</span><input type="text" name="f_razon_social" maxlength="160"></label>
                            <label class="field"><span>Rut</span><input type="text" name="f_rut" maxlength="20"></label>
                            <label class="field"><span>Dirección</span><input type="text" name="f_direccion" maxlength="200"></label>
                            <label class="field"><span>Giro</span><input type="text" name="f_giro" maxlength="120"></label>
                            <label class="field"><span>Contacto</span><input type="text" name="f_contacto" maxlength="120"></label>
                        </fieldset>
                        <fieldset class="stack law-fieldset">
                            <legend>Datos de despacho</legend>
                            <label class="field"><span>Dirección</span><input type="text" name="d_direccion" maxlength="200"></label>
                            <label class="field"><span>Comuna</span><input type="text" name="d_comuna" maxlength="80"></label>
                            <label class="field"><span>Código postal</span><input type="text" name="d_codigo_postal" maxlength="20"></label>
                            <label class="field"><span>Contacto</span><input type="text" name="d_contacto" maxlength="120"></label>
                        </fieldset>
                    </div>
                </div>
                <div class="quote-totals">
                    <label class="field"><span>Descuento general %</span><input type="number" name="descuento_general" min="0" max="100" step="any" inputmode="decimal"></label>
                    <dl data-quote-totals></dl>
                    <p class="small" data-quote-discount></p>
                </div>
            </div>

            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <button type="button" class="btn danger" data-quote-action="eliminar" hidden><svg class="i"><use href="#i-trash"/></svg>Eliminar</button>
                <span class="spacer"></span>
                <button type="button" class="btn secondary" data-quote-action="pdf"><svg class="i"><use href="#i-download"/></svg>Descargar PDF</button>
                <button type="button" class="btn secondary" data-quote-action="editar" hidden>Volver a editar</button>
                <button type="button" class="btn secondary" data-quote-action="devolver" hidden>Devolver</button>
                <button type="button" class="btn" data-quote-action="aprobar" hidden>Aprobar</button>
                <button type="button" class="btn secondary" data-quote-action="rechazada" hidden>Rechazada</button>
                <button type="button" class="btn secondary" data-quote-action="enviada" hidden>Marcar enviada</button>
                <button type="button" class="btn" data-quote-action="aceptada" hidden>Aceptada</button>
                <button type="button" class="btn secondary" data-quote-action="guardar" hidden>Guardar borrador</button>
                <button type="button" class="btn" data-quote-action="emitir" hidden>Emitir</button>
            </div>
        </form>
    </div>

    {{-- Producto del catálogo --}}
    <div class="overlay" data-panel="product" hidden>
        <form class="panel" data-product-form role="dialog" aria-modal="true" aria-labelledby="product-title" novalidate>
            <div class="panel-head">
                <h2 id="product-title">Producto</h2>
                <button type="button" class="icon-btn" data-action="product-close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <div class="stack">
                <div class="two">
                    <label class="field"><span>Código</span><input type="text" name="codigo" maxlength="40" required></label>
                    <label class="field"><span>Unidad</span><input type="text" name="unidad" maxlength="40" placeholder="licencia, equipo, curso…"></label>
                </div>
                <label class="field"><span>Nombre</span><input type="text" name="nombre" maxlength="160" required></label>
                <label class="field"><span>Descripción</span><textarea name="descripcion" rows="3" maxlength="2000"></textarea></label>
                <label class="field"><span>Ficha técnica (URL)</span>
                    <span class="row tight"><input type="url" name="ficha_url" maxlength="500" placeholder="https://…/ficha.pdf" inputmode="url" autocomplete="off"><a class="btn small secondary" data-product-ficha-open target="_blank" rel="noopener noreferrer" hidden>Abrir</a></span>
                    <small>Dirección pública (https) del PDF o página de la ficha. Va como enlace en el PDF de cada cotización que incluya el producto.</small></label>
                <div class="two" data-product-prices></div>
                <label class="check"><input type="checkbox" name="activo" checked> <span>Disponible para cotizar</span></label>
            </div>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <button type="button" class="btn danger" data-action="product-delete" hidden><svg class="i"><use href="#i-trash"/></svg>Eliminar</button>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="product-close">Cancelar</button>
                <button class="btn" type="submit"><svg class="i"><use href="#i-check"/></svg>Guardar</button>
            </div>
        </form>
    </div>

    {{-- Correo de seguimiento: vista previa y edición --}}
    <div class="overlay" data-panel="followup" hidden>
        <form class="panel" data-followup-form role="dialog" aria-modal="true" aria-labelledby="followup-title" novalidate>
            <div class="panel-head">
                <h2 id="followup-title" data-fu-title>Correo de seguimiento</h2>
                <button type="button" class="icon-btn" data-action="fu-close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <div class="stack">
                <dl class="fu-meta">
                    <div><dt>Para</dt><dd data-fu-to></dd></div>
                    <div><dt>De</dt><dd data-fu-from></dd></div>
                    <div><dt>Respuestas a</dt><dd data-fu-reply></dd></div>
                    <div><dt>Sale</dt><dd data-fu-when></dd></div>
                </dl>
                <p class="note" data-fu-warning hidden></p>
                <label class="field"><span>Asunto</span><input type="text" name="asunto" maxlength="200" required></label>
                <label class="field"><span>Mensaje</span><textarea name="cuerpo" rows="12" maxlength="5000" required></textarea>
                    <small>Al pie se agrega solo el enlace para darse de baja.</small></label>
            </div>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <button type="button" class="btn danger" data-action="fu-cancel"><svg class="i"><use href="#i-close"/></svg>No enviar</button>
                <span class="spacer"></span>
                <button type="button" class="btn secondary" data-action="fu-send">Enviar ahora</button>
                <button class="btn" type="submit"><svg class="i"><use href="#i-check"/></svg>Guardar cambios</button>
            </div>
        </form>
    </div>

    {{-- Avisos por correo --}}
    <div class="overlay" data-panel="alerts" hidden>
        <form class="panel" data-alerts-form role="dialog" aria-modal="true" aria-labelledby="alerts-title" novalidate>
            <div class="panel-head">
                <h2 id="alerts-title">Avisos por correo</h2>
                <button type="button" class="icon-btn" data-action="close-alerts" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <div class="stack">
                <label class="check"><input type="checkbox" name="resumen"> <span><strong>Resumen diario</strong> (07:30): tus seguimientos de hoy y vencidos<span data-sup-only hidden> y el estado del equipo, con lo de ayer: nuevos, ganados y perdidos</span>.</span></label>
                <label class="check"><input type="checkbox" name="inmediatos"> <span><strong>Avisos inmediatos</strong> cuando otra persona te agrega un prospecto, cambia la etapa de uno tuyo o te lo reasigna<span data-sup-only hidden>, y cuando alguien del equipo gana o pierde uno</span>. Tus propios cambios no generan correos.</span></label>
                <p class="muted small">Por seguridad, los correos no llevan el nombre ni la institución del prospecto (van cifrados): muestran etapa, temperatura, monto y país, con un enlace a la ficha.</p>
            </div>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close-alerts">Cancelar</button>
                <button class="btn" type="submit"><svg class="i"><use href="#i-check"/></svg>Guardar</button>
            </div>
        </form>
    </div>

    <p class="toast" data-toast role="status" aria-live="polite" hidden></p>
</section>
@endsection
