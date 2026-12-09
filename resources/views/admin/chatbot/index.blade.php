@extends('layouts.app', ['page' => 'resources/js/pages/chatbot.js'])
@section('title', 'ChatBot')

@section('content')
<section id="chatbot">
    <script type="application/json" id="config">@json($config)</script>

    <nav class="tabs" aria-label="ChatBot">
        <a href="#" data-tab-link="articles"><svg class="i"><use href="#i-help"/></svg>Preguntas <span class="count-pill" data-count="articles"></span></a>
        <a href="#pendientes" data-tab-link="pending"><svg class="i"><use href="#i-inbox"/></svg>Sin respuesta <span class="count-pill" data-count="pending" hidden></span></a>
        <a href="#probar" data-tab-link="test"><svg class="i"><use href="#i-eye"/></svg>Probar</a>
    </nav>

    <div data-view="articles">
        <p class="muted">Preguntas y respuestas del asistente de <strong>Ayuda</strong>. Cada una la ven solo los perfiles marcados (y, si se indica, quien tenga el módulo). El perfil se calcula en el momento: al cambiar el rol de alguien, cambia lo que ve.</p>
        <div class="toolbar">
            <label class="search"><svg class="i"><use href="#i-search"/></svg><span class="sr">Buscar pregunta</span><input type="search" data-filter="q" placeholder="Buscar en preguntas y respuestas…"></label>
            <label class="field inline"><span class="sr">Categoría</span><select data-filter="categoria"><option value="">Todas las categorías</option></select></label>
            <label class="field inline"><span class="sr">Perfil</span><select data-filter="perfil"><option value="">Todos los perfiles</option></select></label>
            <span class="spacer"></span>
            <button type="button" class="btn" data-action="new"><svg class="i"><use href="#i-plus"/></svg>Nueva pregunta</button>
            <a class="btn secondary" href="{{ route('admin.chatbot.export') }}" download><svg class="i"><use href="#i-download"/></svg>Exportar</a>
            <label class="btn secondary file-btn"><svg class="i"><use href="#i-upload"/></svg>Importar<input type="file" accept="application/json,.json" data-import hidden></label>
        </div>
        <div class="vault-table-wrap">
            <table class="vault chatbot-table">
                <thead><tr><th scope="col">Pregunta</th><th scope="col">Perfiles</th><th scope="col">Módulo</th><th scope="col" class="num" title="Veces que se mostró">Consultas</th><th scope="col" class="num">Le sirvió</th><th scope="col">Estado</th></tr></thead>
                <tbody data-rows></tbody>
            </table>
        </div>
        <p class="muted small" data-empty hidden>No hay preguntas con estos filtros.</p>
    </div>

    <div data-view="pending" hidden>
        <p class="muted">Lo que las personas escribieron y el asistente no supo responder, agrupado. Se guarda sin el nombre de quien preguntó, con correos y números enmascarados, y se borra a los <span data-retention></span> días. Las que dicen <em>[No sirvió]</em> son respuestas marcadas con 👎.</p>
        <div class="vault-table-wrap" data-pending-table>
            <table class="vault">
                <thead><tr><th scope="col">Pregunta</th><th scope="col" class="num">Veces</th><th scope="col">Perfil</th><th scope="col">Página</th><th scope="col">Última vez</th><th scope="col"><span class="sr">Acciones</span></th></tr></thead>
                <tbody data-pending-rows></tbody>
            </table>
        </div>
        <div class="card empty" data-pending-empty hidden>
            <svg class="i"><use href="#i-check"/></svg>
            <h2>No hay preguntas sin respuesta</h2>
            <p class="muted">Cuando alguien pregunte algo que el asistente no sepa, aparecerá aquí para que agregues la respuesta.</p>
        </div>
    </div>

    <div data-view="test" hidden>
        <p class="muted">Simula a una persona: marca sus perfiles y módulos y escribe una pregunta. Verás exactamente lo que le respondería el asistente.</p>
        <div class="card stack">
            <fieldset class="chips-fieldset"><legend>Perfiles</legend><div data-test-perfiles></div></fieldset>
            <fieldset class="chips-fieldset"><legend>Módulos</legend><div data-test-modulos></div></fieldset>
            <p class="muted small" data-test-count></p>
            <form class="row" data-test-form novalidate>
                <label class="field grow"><span class="sr">Pregunta</span><input type="text" name="q" maxlength="300" placeholder="Por ejemplo: cómo creo un usuario"></label>
                <button class="btn" type="submit">Probar</button>
            </form>
        </div>
        <div class="card stack ayuda-preview" data-test-result hidden></div>
    </div>

    {{-- Editor de una pregunta --}}
    <div class="overlay" data-panel="article" hidden>
        <form class="panel panel-xl" data-article-form role="dialog" aria-modal="true" aria-labelledby="article-title" novalidate>
            <div class="panel-head">
                <h2 id="article-title" data-article-title>Nueva pregunta</h2>
                <button type="button" class="icon-btn" data-action="close" title="Cerrar"><svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar</span></button>
            </div>
            <div class="lead-grid">
                <section class="stack">
                    <label class="field"><span>Pregunta (como la escribiría alguien)</span><input type="text" name="titulo" maxlength="200" required placeholder="¿Cómo cargo la ficha técnica de un producto?"></label>
                    <label class="field"><span>Otras formas de preguntarlo <small class="muted">(una por línea; ayudan a encontrarla)</small></span><textarea name="variantes" rows="4" placeholder="subir ficha técnica&#10;url de la ficha"></textarea></label>
                    <label class="field"><span>Respuesta</span><textarea name="respuesta" rows="12" maxlength="8000" required></textarea>
                        <small>Formato: <code>1.</code> pasos numerados · <code>-</code> viñetas · <code>**negrita**</code> · enlaces <code>[Abrir Ventas](/ventas)</code> (rutas internas o https). Deja una línea en blanco entre párrafos.</small></label>
                    <div class="two">
                        <label class="field"><span>Categoría</span><input type="text" name="categoria" maxlength="60" list="chatbot-categorias" required></label>
                        <label class="field"><span>Solo con el módulo</span><select name="modulo"><option value="">Sin requisito de módulo</option></select></label>
                    </div>
                    <datalist id="chatbot-categorias"></datalist>
                    <fieldset class="chips-fieldset"><legend>La ven estos perfiles</legend><div data-article-perfiles></div></fieldset>
                    <div class="two">
                        <label class="field"><span>Orden dentro de la categoría</span><input type="number" name="orden" min="0" max="100000" step="1"></label>
                        <label class="check"><input type="checkbox" name="activo" checked> <span>Activa (visible en el asistente)</span></label>
                    </div>
                    <p class="muted small" data-article-stats></p>
                </section>
                <section class="stack">
                    <h3 class="small">Vista previa</h3>
                    <div class="ayuda-preview card" data-article-preview></div>
                </section>
            </div>
            <div class="panel-foot">
                <p class="status" role="status" aria-live="polite"></p>
                <button type="button" class="btn danger" data-action="delete" hidden><svg class="i"><use href="#i-trash"/></svg>Eliminar</button>
                <span class="spacer"></span>
                <button class="btn secondary" type="button" data-action="close">Cancelar</button>
                <button class="btn" type="submit"><svg class="i"><use href="#i-check"/></svg>Guardar</button>
            </div>
        </form>
    </div>

    <p class="toast" data-toast role="status" aria-live="polite" hidden></p>
</section>
@endsection
