@extends('layouts.app', ['page' => 'resources/js/pages/boveda.js'])
@section('title', 'Mis claves de aplicación')

@section('topbar')
    <button type="button" class="btn small secondary" data-action="lock" title="Bloquear" hidden><svg class="i"><use href="#i-lock"/></svg><span class="btn-label">Bloquear</span></button>
@endsection

@section('content')
<section id="boveda">
    <script type="application/json" id="config">@json($config)</script>

    {{-- Claves bloqueadas --}}
    <form class="card narrow" data-state="locked" hidden novalidate>
        <h2>Tus claves están bloqueadas</h2>
        <p class="muted">Ingresa tu contraseña maestra para descifrar tus productos en este navegador.</p>
        <label class="field">
            <span>Contraseña maestra</span>
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button class="btn" type="submit"><svg class="i"><use href="#i-lock"/></svg>Desbloquear</button>
        <p class="status" role="status" aria-live="polite"></p>
    </form>

    {{-- Claves desbloqueadas --}}
    <div data-state="unlocked" hidden>
        <div class="toolbar">
            <label class="search">
                <svg class="i"><use href="#i-search"/></svg>
                <span class="sr">Buscar</span>
                <input type="search" data-search placeholder="Buscar por producto, usuario o comentario">
            </label>
            <button type="button" class="btn" data-action="new"><svg class="i"><use href="#i-plus"/></svg>Nuevo producto</button>
        </div>
        <p class="count" data-count></p>

        <div class="vault-table-wrap" data-table>
            <table class="vault">
                <thead>
                    <tr>
                        <th scope="col">Producto</th>
                        <th scope="col">Usuario</th>
                        <th scope="col">Contraseña</th>
                        <th scope="col">Comentario</th>
                        <th scope="col"><span class="sr">Acciones</span></th>
                    </tr>
                </thead>
                <tbody data-items></tbody>
            </table>
        </div>

        <div class="card empty" data-empty hidden>
            <svg class="i"><use href="#i-vault"/></svg>
            <h2 data-empty-title>Aún no tienes claves de aplicación</h2>
            <p class="muted" data-empty-text>Agrega tu primer producto, por ejemplo Zoom, con su usuario, contraseña y comentarios.</p>
            <button type="button" class="btn" data-action="new"><svg class="i"><use href="#i-plus"/></svg>Nuevo producto</button>
        </div>

    </div>

    {{-- Editor (crear / editar) --}}
    <div class="overlay" data-panel="editor" hidden>
        <form class="panel panel-xl" data-editor role="dialog" aria-modal="true" aria-labelledby="editor-title" novalidate>
            <div class="panel-head">
                <h2 id="editor-title" data-editor-title>Nuevo producto</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <div class="editor-grid">
                <div class="stack">
                    <label class="field">
                        <span>Producto o servicio</span>
                        <input type="text" name="producto" maxlength="120" required placeholder="Zoom, banco, plataforma…">
                    </label>
                    <label class="field">
                        <span>Usuario</span>
                        <input type="text" name="usuario" maxlength="255" autocomplete="off" spellcheck="false">
                    </label>
                    <div class="field">
                        <label for="editor-pass"><span>Contraseña</span></label>
                        <div class="input-row">
                            <input id="editor-pass" type="password" name="contrasena" maxlength="500" autocomplete="new-password" spellcheck="false">
                            <button type="button" class="icon-btn" data-action="toggle-editor-pass" aria-pressed="false" title="Mostrar contraseña"><svg class="i"><use href="#i-eye"/></svg><span class="sr">Mostrar contraseña</span></button>
                            <button type="button" class="btn small secondary" data-action="generate"><svg class="i"><use href="#i-dice"/></svg>Generar</button>
                        </div>
                    </div>
                    <label class="field">
                        <span>Dirección web</span>
                        <input type="url" name="url" maxlength="500" placeholder="https://">
                    </label>
                    <p class="muted small" data-editor-note></p>
                </div>
                <label class="editor-comment">
                    <span>Comentarios</span>
                    <textarea name="comentario" maxlength="20000" placeholder="Plan contratado, quién lo paga, correo de recuperación, preguntas de seguridad, licencias…"></textarea>
                    <small data-comment-count>0 / 20.000</small>
                </label>
            </div>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close">Cancelar</button>
                <button class="btn" type="submit">Guardar producto</button>
            </div>
        </form>
    </div>

    {{-- Ficha completa ("Ver más") --}}
    <div class="overlay" data-panel="detail" hidden>
        <div class="panel panel-xl" data-detail role="dialog" aria-modal="true" aria-labelledby="detail-title">
            <div class="panel-head">
                <h2 id="detail-title" data-f="producto"></h2>
                <span class="badge" data-f="badge" hidden></span>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <div class="detail-grid">
                <dl class="detail-fields">
                    <div>
                        <dt>Usuario</dt>
                        <dd class="cell-line"><span data-f="usuario"></span><button type="button" class="icon-btn" data-act="copy-user" title="Copiar usuario"><svg class="i"><use href="#i-copy"/></svg><span class="sr">Copiar usuario</span></button></dd>
                    </div>
                    <div>
                        <dt>Contraseña</dt>
                        <dd class="cell-line"><span class="secret" data-f="contrasena">••••••••</span><button type="button" class="icon-btn" data-act="toggle" aria-pressed="false" title="Mostrar contraseña"><svg class="i"><use href="#i-eye"/></svg><span class="sr">Mostrar contraseña</span></button><button type="button" class="icon-btn" data-act="copy-pass" title="Copiar contraseña"><svg class="i"><use href="#i-copy"/></svg><span class="sr">Copiar contraseña</span></button></dd>
                    </div>
                    <div data-row="url">
                        <dt>Dirección web</dt>
                        <dd><a data-f="url" target="_blank" rel="noopener noreferrer"></a></dd>
                    </div>
                    <div>
                        <dt>Acceso</dt>
                        <dd data-f="access"></dd>
                    </div>
                    <div>
                        <dt>Última modificación</dt>
                        <dd data-f="updated"></dd>
                    </div>
                </dl>
                <section class="detail-comment" aria-labelledby="detail-comment-title">
                    <h3 id="detail-comment-title">Comentarios</h3>
                    <div class="comment-full" data-f="comentario-full"></div>
                </section>
            </div>
            <div class="panel-foot">
                <button type="button" class="btn danger" data-act="delete"><svg class="i"><use href="#i-trash"/></svg>Eliminar</button>
                <span class="spacer"></span>
                <button type="button" class="btn secondary" data-act="share"><svg class="i"><use href="#i-share"/></svg>Compartir</button>
                <button type="button" class="btn" data-act="edit"><svg class="i"><use href="#i-edit"/></svg>Editar</button>
            </div>
        </div>
    </div>

    {{-- Compartir --}}
    <div class="overlay" data-panel="share" hidden>
        <div class="panel" role="dialog" aria-modal="true" aria-labelledby="share-heading">
            <div class="panel-head">
                <h2 id="share-heading">Compartir «<span data-share-title></span>»</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <h3 class="small muted">Personas con acceso</h3>
            <ul class="share-list" data-share-list></ul>
            <p class="muted small" data-share-empty>Todavía no lo compartes con nadie.</p>

            <form data-share-form class="stack" novalidate>
                <h3 class="small muted">Agregar persona</h3>
                <label class="field">
                    <span>Persona</span>
                    <select name="user_id" required></select>
                </label>
                <label class="field">
                    <span>Permiso</span>
                    <select name="permission">
                        <option value="view">Solo ver</option>
                        <option value="edit">Ver y editar</option>
                    </select>
                </label>
                <p class="muted small">Huella de su llave: <code data-recipient-fp>—</code></p>
                <div class="row">
                    <button class="btn" type="submit"><svg class="i"><use href="#i-share"/></svg>Compartir</button>
                    <button class="btn secondary" type="button" data-action="close">Cerrar</button>
                </div>
            </form>
            <p class="status" role="status" aria-live="polite"></p>
        </div>
    </div>

    <p class="toast" data-toast role="status" aria-live="polite" hidden></p>

    {{-- Plantillas: se rellenan con textContent, nunca con HTML --}}
    <template id="item-template">
        <tr class="item">
            <td class="c-prod" data-label="Producto">
                <div class="prod">
                    <span class="prod-mark" data-f="initial" aria-hidden="true"></span>
                    <div class="prod-body">
                        <button type="button" class="prod-name" data-act="more" data-f="producto"></button>
                        <a class="prod-url" data-f="url" target="_blank" rel="noopener noreferrer"></a>
                        <span><span class="badge" data-f="badge" hidden></span></span>
                    </div>
                </div>
            </td>
            <td class="c-user" data-label="Usuario">
                <div class="cell-line"><span data-f="usuario"></span><button type="button" class="icon-btn" data-act="copy-user" title="Copiar usuario"><svg class="i"><use href="#i-copy"/></svg><span class="sr">Copiar usuario</span></button></div>
            </td>
            <td class="c-pass" data-label="Contraseña">
                <div class="cell-line"><span class="secret" data-f="contrasena">••••••••</span><button type="button" class="icon-btn" data-act="toggle" aria-pressed="false" title="Mostrar contraseña"><svg class="i"><use href="#i-eye"/></svg><span class="sr">Mostrar contraseña</span></button><button type="button" class="icon-btn" data-act="copy-pass" title="Copiar contraseña"><svg class="i"><use href="#i-copy"/></svg><span class="sr">Copiar contraseña</span></button></div>
            </td>
            <td class="c-com" data-label="Comentario">
                <p class="clamp" data-f="comentario"></p>
                <button type="button" class="link" data-act="more" data-more hidden>Ver más</button>
            </td>
            <td class="c-act">
                <button type="button" class="icon-btn" data-act="edit" title="Editar"><svg class="i"><use href="#i-edit"/></svg><span class="sr">Editar</span></button>
                <button type="button" class="icon-btn" data-act="share" title="Compartir"><svg class="i"><use href="#i-share"/></svg><span class="sr">Compartir</span></button>
                <button type="button" class="icon-btn danger" data-act="delete" title="Eliminar"><svg class="i"><use href="#i-trash"/></svg><span class="sr">Eliminar</span></button>
            </td>
        </tr>
    </template>

    <template id="share-row-template">
        <li>
            <span><strong data-f="name"></strong> <span class="muted small" data-f="email"></span></span>
            <span class="badge" data-f="permission"></span>
            <button type="button" class="link danger-text" data-act="revoke">Quitar acceso</button>
        </li>
    </template>
</section>
@endsection
