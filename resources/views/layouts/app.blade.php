<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Bóveda') · {{ config('empresa.nombre') }}</title>
    <script src="{{ asset('preferencias.js') }}"></script>
    @vite(array_values(array_filter(['resources/css/app.css', 'resources/js/shell.js', $page ?? null])))
    {{-- después de app.css para que el color de la empresa prevalezca --}}
    <link rel="stylesheet" href="{{ route('marca.css') }}">
    @auth
        @if (auth()->user()->hasModule('calendario'))
            {{-- app instalable del calendario (también sin conexión) --}}
            <link rel="manifest" href="{{ asset('manifest.json') }}">
            <meta name="theme-color" content="#1f5fbf">
            <link rel="apple-touch-icon" href="{{ asset('icons/icon-192.png') }}">
        @endif
    @endauth
</head>
@auth
<body class="is-app">
    @include('partials.icons')
    <div class="shell">
        <aside class="sidebar" id="sidebar" data-sidebar>
            <div class="side-head">
                <a href="{{ route('inicio') }}" class="brand" title="{{ config('empresa.nombre') }}">
                    <img src="{{ config('empresa.logo') }}" alt="" width="32" height="32">
                    <span><strong>{{ config('empresa.nombre') }}</strong><small>Bóveda de accesos</small></span>
                </a>
                <button type="button" class="icon-btn side-close" data-menu-close title="Cerrar menú">
                    <svg class="i"><use href="#i-close"/></svg><span class="sr">Cerrar menú</span>
                </button>
            </div>
            <nav class="side-nav" aria-label="Principal">
                @php($me = auth()->user())
                @if ($me->hasModule('claves'))
                    <a href="{{ route('boveda') }}" title="Mis claves de aplicación" data-nav="todos" @class(['nav-item', 'active' => request()->routeIs('boveda')])>
                        <svg class="i"><use href="#i-vault"/></svg><span>Mis claves de aplicación</span>
                    </a>
                    <a href="{{ route('boveda') }}#compartidos" title="Claves compartidas conmigo" data-nav="compartidos" class="nav-item">
                        <svg class="i"><use href="#i-shared"/></svg><span>Compartidas conmigo</span>
                    </a>
                @endif
                @if ($me->hasModule('calendario'))
                    <a href="{{ route('calendario') }}" title="Calendario" @class(['nav-item', 'active' => request()->routeIs('calendario')])>
                        <svg class="i"><use href="#i-calendar"/></svg><span>Calendario</span>
                    </a>
                @endif
                @if ($me->hasModule('listas'))
                    <a href="{{ route('listas') }}" title="Bases de datos" @class(['nav-item', 'active' => request()->routeIs('listas')])>
                        <svg class="i"><use href="#i-db"/></svg><span>Bases de datos</span>
                    </a>
                @endif
                @if ($me->hasModule('mercado_publico'))
                    <a href="{{ route('mercado.buscar') }}" title="Mercado Público" @class(['nav-item', 'active' => request()->routeIs('mercado.*', 'admin.mercado*')])>
                        <svg class="i"><use href="#i-tender"/></svg><span>Mercado Público</span>
                    </a>
                @endif
                @if ($me->hasModule('ventas'))
                    <a href="{{ route('ventas') }}" title="Ventas" @class(['nav-item', 'active' => request()->routeIs('ventas')])>
                        <svg class="i"><use href="#i-sales"/></svg><span>Ventas</span>
                    </a>
                @endif
                @if ($me->is_admin)
                    <p class="nav-group">Administración</p>
                    @if ($me->hasModule('usuarios'))
                        <a href="{{ route('admin.usuarios') }}" title="Usuarios" @class(['nav-item', 'active' => request()->routeIs('admin.usuarios*')])>
                            <svg class="i"><use href="#i-users"/></svg><span>Usuarios</span>
                        </a>
                    @endif
                    <a href="{{ route('admin.modulos') }}" title="Asignar módulos" @class(['nav-item', 'active' => request()->routeIs('admin.modulos*')])>
                        <svg class="i"><use href="#i-grid"/></svg><span>Asignar módulos</span>
                    </a>
                    <a href="{{ route('admin.chatbot') }}" title="ChatBot: preguntas del asistente de ayuda" @class(['nav-item', 'active' => request()->routeIs('admin.chatbot*')])>
                        <svg class="i"><use href="#i-help"/></svg><span>ChatBot</span>
                    </a>
                    @if ($me->hasModule('auditoria'))
                        <a href="{{ route('admin.auditoria.bitacora') }}" title="Auditoría" @class(['nav-item', 'active' => request()->routeIs('admin.auditoria*')])>
                            <svg class="i"><use href="#i-audit"/></svg><span>Auditoría</span>
                        </a>
                    @endif
                @endif
                <p class="nav-group">Mi cuenta</p>
                <a href="{{ route('perfil') }}" title="Mi perfil" @class(['nav-item', 'active' => request()->routeIs('perfil')])>
                    <svg class="i"><use href="#i-user"/></svg><span>Mi perfil</span>
                </a>
                <a href="{{ route('privacidad') }}" title="Privacidad y datos" @class(['nav-item', 'active' => request()->routeIs('privacidad')])>
                    <svg class="i"><use href="#i-shield"/></svg><span>Privacidad y datos</span>
                </a>
            </nav>
            <div class="side-foot">
                <a href="{{ route('perfil') }}" class="who-link" title="Mi perfil">
                    <span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span>
                    <span class="who"><strong>{{ auth()->user()->name }}</strong><small>{{ auth()->user()->is_admin ? 'Administrador' : 'Usuario' }}</small></span>
                </a>
                <form method="POST" action="{{ route('logout') }}" data-logout>
                    @csrf
                    <button class="icon-btn" type="submit" title="Salir"><svg class="i"><use href="#i-logout"/></svg><span class="sr">Salir</span></button>
                </form>
            </div>
        </aside>
        <div class="scrim" data-scrim hidden></div>

        <div class="main-col">
            <header class="topbar">
                <button type="button" class="icon-btn menu-btn" data-menu aria-controls="sidebar" aria-expanded="true" title="Ocultar menú lateral">
                    <svg class="i"><use href="#i-menu"/></svg><span class="sr" data-menu-label>Ocultar menú lateral</span>
                </button>
                <h1 class="page-title" data-page-title>@yield('title', 'Bóveda')</h1>
                <div class="topbar-actions">
                    @yield('topbar')
                    <button type="button" class="btn small secondary ayuda-btn" data-ayuda-open aria-controls="ayuda-panel" aria-expanded="false" title="Ayuda: escribe tu duda"><svg class="i"><use href="#i-help"/></svg><span class="btn-label">Ayuda</span></button>
                    @include('partials.a11y', ['compact' => true])
                </div>
            </header>
            <main id="contenido">
                @yield('content')
            </main>
        </div>
        @include('partials.ayuda')
    </div>
</body>
@else
<body class="is-guest">
    @include('partials.icons')
    <header class="guest-bar">
        <a href="{{ url('/') }}" class="brand">
            <img src="{{ config('empresa.logo') }}" alt="" width="32" height="32">
            <span><strong>{{ config('empresa.nombre') }}</strong><small>Bóveda de accesos</small></span>
        </a>
        @include('partials.a11y')
    </header>
    <main id="contenido" @class(['guest-main', 'doc' => request()->routeIs('privacidad')])>
        @yield('content')
    </main>
    <footer class="footer">
        <a href="{{ route('privacidad') }}">Política de tratamiento de datos</a>
        <span>Tus datos se cifran en este navegador antes de salir de él.</span>
    </footer>
</body>
@endauth
</html>
