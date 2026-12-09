@extends('layouts.app', ['page' => 'resources/js/pages/perfil.js'])
@section('title', 'Mi perfil')

@section('content')
<section id="perfil" class="profile">
    <script type="application/json" id="config">@json($config)</script>

    @if (session('ok'))
        <p class="flash ok" role="status">{{ session('ok') }}</p>
    @endif

    {{-- Datos personales --}}
    <form class="card" method="POST" action="{{ route('perfil.nombre') }}">
        @csrf @method('PUT')
        <div class="section-head">
            <svg class="i"><use href="#i-user"/></svg>
            <h2>Datos personales</h2>
        </div>
        <div class="grid-2">
            <label class="field">
                <span>Nombre</span>
                <input type="text" name="name" value="{{ old('name', $user->name) }}" maxlength="120" required autocomplete="name">
                @error('name') <small class="error">{{ $message }}</small> @enderror
            </label>
            <div class="field">
                <span>Correo</span>
                <p class="readonly">{{ $user->email }}</p>
                <small>Para cambiarlo, pídeselo a un administrador.</small>
            </div>
        </div>
        <div class="row">
            <button class="btn" type="submit">Guardar nombre</button>
            <span class="muted small">Rol: {{ $user->is_admin ? 'Administrador' : 'Usuario' }} · cuenta activa desde {{ $user->activated_at?->timezone(config('boveda.zona_horaria'))->format('d-m-Y') ?? '—' }}</span>
        </div>
    </form>

    {{-- Contraseña maestra --}}
    <div class="card" data-section="password">
        <div class="section-head">
            <svg class="i"><use href="#i-key"/></svg>
            <h2>Contraseña maestra</h2>
        </div>
        <p class="muted">Con ella se cifran tus productos en este navegador. Al cambiarla recibirás una clave de recuperación nueva y se cerrarán tus otras sesiones abiertas.</p>

        <form data-step="password" class="stack" novalidate>
            <div class="grid-3eq">
                <label class="field">
                    <span>Contraseña actual</span>
                    <input type="password" name="current" autocomplete="current-password" required>
                </label>
                <label class="field">
                    <span>Contraseña nueva</span>
                    <input type="password" name="password" autocomplete="new-password" minlength="12" required>
                </label>
                <label class="field">
                    <span>Repite la contraseña nueva</span>
                    <input type="password" name="password_confirmation" autocomplete="new-password" required>
                </label>
            </div>
            <small class="muted">Mínimo 12 caracteres. Una frase larga es más segura y más fácil de recordar.</small>
            <ul class="problems" hidden></ul>
            <div class="row"><button class="btn" type="submit">Cambiar contraseña</button></div>
        </form>

        <div data-step="recovery" class="stack" hidden>
            <h3>Tu nueva clave de recuperación</h3>
            <p class="muted">La anterior dejará de funcionar. <strong>Guárdala ahora</strong>: no se volverá a mostrar.</p>
            <output class="recovery-key" data-recovery-key></output>
            <div class="row">
                <button class="btn secondary" type="button" data-action="copy"><svg class="i"><use href="#i-copy"/></svg>Copiar</button>
                <button class="btn secondary" type="button" data-action="download">Descargar .txt</button>
            </div>
            <label class="check"><input type="checkbox" data-saved><span>Guardé la nueva clave de recuperación en un lugar seguro.</span></label>
            <div class="row">
                <button class="btn" type="button" data-action="continue" disabled>Confirmar cambio de contraseña</button>
                <button class="btn secondary" type="button" data-action="cancel-password">Cancelar</button>
            </div>
        </div>
        <p class="status" role="status" aria-live="polite"></p>
    </div>

    {{-- Dispositivos sin conexión --}}
    <div class="card" data-section="devices">
        <div class="section-head">
            <svg class="i"><use href="#i-calendar"/></svg>
            <h2>Dispositivos para trabajar sin conexión</h2>
        </div>
        <p class="muted">Teléfonos o computadores donde vinculaste el Calendario para usarlo sin señal. Cada vinculación dura {{ \App\Models\TrustedDevice::DAYS }} días. Si pierdes un dispositivo, desvincúlalo aquí: dejará de sincronizar y sus datos locales se borrarán al intentar hacerlo.</p>
        @if ($devices->isEmpty())
            <p class="note">No tienes dispositivos vinculados. Se vinculan desde Calendario → Mi agenda → "Usar sin conexión en este dispositivo".</p>
        @else
            <ul class="share-list">
                @foreach ($devices as $d)
                    <li>
                        <span><strong>{{ $d->name }}</strong>
                            <span class="muted small">
                                @if ($d->isValid()) vence el {{ $d->expires_at->timezone(config('boveda.zona_horaria'))->format('d-m-Y') }} @else <span class="danger-text">vencido</span> @endif
                                · última sincronización: {{ $d->last_sync_at?->timezone(config('boveda.zona_horaria'))->format('d-m-Y H:i') ?? 'nunca' }}
                            </span>
                        </span>
                        <form method="POST" action="{{ route('perfil.dispositivos.destroy', $d->uuid) }}" data-confirm="¿Desvincular «{{ $d->name }}»? Ya no podrá sincronizar.">
                            @csrf @method('DELETE')
                            <button class="link danger-text" type="submit">Desvincular</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    {{-- Huella de la llave pública (verificación avanzada al compartir) --}}
    <details class="card fingerprint-card" data-fingerprint-card>
        <summary>Huella de tu llave pública (verificación avanzada)</summary>
        <p><code data-my-fingerprint>—</code></p>
        <p class="muted small">Solo es necesaria si quieres confirmar, al compartir algo, que nadie sustituyó la llave de la otra persona: comparen sus huellas por otro canal (en persona o por teléfono).</p>
    </details>

    {{-- Transferir mi bóveda --}}
    <div class="card" data-section="transfer">
        <div class="section-head">
            <svg class="i"><use href="#i-transfer"/></svg>
            <h2>Transferir mi bóveda</h2>
        </div>
        <p class="muted">Si dejas la empresa o cambias de funciones, entrega tus productos y bases de datos a otra persona registrada. Pasará a ser su dueña, con permiso para verlos, editarlos y compartirlos, y tú perderás el acceso. Quienes ya tenían acceso compartido lo conservarán.</p>

        @if ($ownedCount === 0 && $ownedListsCount === 0)
            <p class="note">No tienes productos ni bases de datos propias para transferir.</p>
        @else
            <form data-transfer-form class="stack" novalidate>
                <p>Se transferirán <strong data-owned-count>{{ $ownedCount }}</strong> producto(s) y <strong data-owned-lists>{{ $ownedListsCount }}</strong> base(s) de datos propias.</p>
                <div class="grid-2">
                    <label class="field">
                        <span>Transferir a</span>
                        <select name="recipient_id" required>
                            <option value="">Cargando personas…</option>
                        </select>
                    </label>
                    <label class="field">
                        <span>Tu contraseña maestra</span>
                        <input type="password" name="current" autocomplete="current-password" required>
                    </label>
                </div>
                <p class="muted small">Huella de la llave de esa persona: <code data-recipient-fp>—</code></p>
                <label class="check"><input type="checkbox" name="entiendo" required><span>Entiendo que dejaré de ser dueño o dueña de estos productos y bases de datos, y que esta acción no se puede deshacer.</span></label>
                <div class="row">
                    <button class="btn" type="submit"><svg class="i"><use href="#i-transfer"/></svg>Transferir mi bóveda</button>
                </div>
            </form>
        @endif
        <p class="status" role="status" aria-live="polite"></p>
    </div>

    {{-- Eliminar mi cuenta --}}
    <div class="card" data-section="delete">
        <div class="section-head">
            <svg class="i"><use href="#i-shield"/></svg>
            <h2>Mis datos y privacidad</h2>
        </div>
        <p class="muted">De acuerdo con la Ley N° 21.719 sobre protección de datos personales, puedes eliminar tu cuenta de forma permanente. Revisa la <a href="{{ route('privacidad') }}">política de tratamiento de datos</a>.</p>

        <div class="danger-zone">
            <h3><svg class="i"><use href="#i-alert"/></svg>Esta acción es permanente e irreversible</h3>
            <p>Se eliminarán tu cuenta, tu perfil, tus llaves de cifrado, tus {{ $ownedCount }} producto(s) propio(s), tus {{ $ownedListsCount }} base(s) de datos con todos sus registros y tu acceso a lo que otras personas compartieron contigo. No podrás recuperar esta información una vez confirmada la eliminación.</p>
            @if ($ownedCount > 0 || $ownedListsCount > 0)
                <p class="hint">Si otras personas necesitan tus productos o bases de datos, transfiérelos antes en la sección anterior.</p>
            @endif

            @if ($deletionBlocker)
                <p class="blocker" role="alert">{{ $deletionBlocker }}</p>
            @else
                <form data-delete-form class="stack" novalidate>
                    <div class="grid-2">
                        <label class="field">
                            <span>Contraseña maestra actual *</span>
                            <input type="password" name="current" autocomplete="current-password" required>
                        </label>
                        <label class="field">
                            <span>Escribe <strong>ELIMINAR</strong> para confirmar *</span>
                            <input type="text" name="confirmacion" autocomplete="off" spellcheck="false" placeholder="ELIMINAR" required>
                        </label>
                    </div>
                    <div class="row">
                        <button class="btn btn-destroy" type="submit" disabled><svg class="i"><use href="#i-trash"/></svg>Eliminar mi cuenta permanentemente</button>
                        <button class="btn secondary" type="reset">Cancelar</button>
                    </div>
                </form>
            @endif
            <p class="status" role="status" aria-live="polite"></p>
        </div>
    </div>
</section>
@endsection
