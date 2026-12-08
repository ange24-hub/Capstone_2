@php($isHome = request()->routeIs('home'))
@php($usesPublicLayout = auth()->guest() || $isHome)
<!doctype html>
<html lang="en" class="municipal-ui">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#15594e">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="preload" href="{{ asset('fonts/roboto/RobotoLatin.woff2') }}" as="font" type="font/woff2" crossorigin>
    <title>{{ config('app.name', 'RBIM') }} | Municipality of Tomas Oppus</title>
    @if($isHome)
        <style>@layer print-overrides, tailwind-workspace, system-ui, navy-palette, portal, civic, workspace-headers, theme, base, components, utilities, interface-type;</style>
    @else
        <style>@layer interface-type, print-overrides, tailwind-workspace, system-ui, navy-palette, portal, civic, workspace-headers, theme, base, components, utilities;</style>
    @endif
    <link rel="stylesheet" href="{{ asset('css/professional-workspace.css') }}?v={{ filemtime(public_path('css/professional-workspace.css')) }}" media="screen">
    @if(request()->routeIs('barangay.document-requests.index'))
        <link rel="stylesheet" href="{{ asset('css/document-requests.css') }}?v={{ filemtime(public_path('css/document-requests.css')) }}" media="screen">
    @endif
    @if(request()->routeIs('register'))
        <link rel="stylesheet" href="{{ asset('css/registration.css') }}?v={{ filemtime(public_path('css/registration.css')) }}" media="screen">
    @endif
    @if(request()->routeIs('dashboard.barangay', 'barangay.resident-approvals.index', 'barangay.document-requests.index', 'barangay.rbi-updates.index'))
        <link rel="stylesheet" href="{{ asset('css/barangay-dashboard-refinement.css') }}?v={{ filemtime(public_path('css/barangay-dashboard-refinement.css')) }}" media="screen">
    @endif
    @if(!$usesPublicLayout && auth()->user()->hasRole(App\Models\User::ROLE_MUNICIPAL_LGU))
        <link rel="stylesheet" href="{{ asset('css/municipal-admin-theme.css') }}?v={{ filemtime(public_path('css/municipal-admin-theme.css')) }}" media="screen">
    @endif
    <link rel="stylesheet" href="{{ asset('css/rbim.css') }}?v={{ filemtime(public_path('css/rbim.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/portal-template.css') }}?v={{ filemtime(public_path('css/portal-template.css')) }}" media="screen">
    <link rel="stylesheet" href="{{ asset('css/workspace-headers.css') }}?v={{ filemtime(public_path('css/workspace-headers.css')) }}" media="screen">
    <link rel="stylesheet" href="{{ asset('css/workspace-sidebar.css') }}?v={{ filemtime(public_path('css/workspace-sidebar.css')) }}" media="screen">
    <link rel="stylesheet" href="{{ asset('css/profile-navigation.css') }}?v={{ filemtime(public_path('css/profile-navigation.css')) }}" media="screen">
    <link rel="stylesheet" href="{{ asset('css/print.css') }}?v={{ filemtime(public_path('css/print.css')) }}">
    @vite('resources/css/app.css')
    @if(!$usesPublicLayout)
        <link rel="stylesheet" href="{{ asset('css/assistant.css') }}?v={{ filemtime(public_path('css/assistant.css')) }}" media="screen">
    @endif
    @stack('head')
    <link rel="stylesheet" href="{{ asset('css/system-ui.css') }}?v={{ filemtime(public_path('css/system-ui.css')) }}" media="screen">
    <link rel="stylesheet" href="{{ asset('css/portal-polish.css') }}?v={{ filemtime(public_path('css/portal-polish.css')) }}" media="screen">
    @if(!$usesPublicLayout)
        <link rel="stylesheet" href="{{ asset('css/workspace-pages.css') }}?v={{ filemtime(public_path('css/workspace-pages.css')) }}" media="screen">
    @endif
    @if(request()->routeIs('login', 'register'))
        <link rel="stylesheet" href="{{ asset('css/portal-access.css') }}?v={{ filemtime(public_path('css/portal-access.css')) }}" media="screen">
    @endif
    @if(request()->routeIs('dashboard.barangay', 'dashboard.municipal', 'dashboard.resident'))
        <link rel="stylesheet" href="{{ asset('css/overview.css') }}?v={{ filemtime(public_path('css/overview.css')) }}" media="screen">
    @endif
</head>
<body @if(!$usesPublicLayout) class="professional-shell {{ request()->routeIs('spatial.index') ? '' : 'tailwind-workspace' }} {{ !request()->routeIs('barangay.rbi-updates.*', 'rbi-updates.*') ? 'professional-content' : '' }} role-{{ str_replace('_', '-', auth()->user()->role) }} {{ request()->routeIs('dashboard.barangay', 'dashboard.municipal', 'dashboard.resident') ? 'dashboard-workspace' : '' }} {{ request()->routeIs('barangay.registry.*', 'registry.*', 'barangay.document-requests.index', 'migration.dashboard', 'municipal.prediction-forecast', 'spatial.index') ? 'wide-workspace' : '' }} {{ !request()->routeIs('dashboard.*') ? 'focused-workspace' : '' }}" @elseif($isHome) class="professional-public" @else class="professional-public tailwind-workspace" @endif>
    <a class="skip-link" href="#main-content">Skip to main content</a>
    @if($usesPublicLayout)
        <div class="public-shell">
            @if($isHome)
                <div class="ph-government-bar">
                    <div><span>Republic of the Philippines</span><span>Municipality of Tomas Oppus, Southern Leyte</span></div>
                </div>
            @endif
            <header class="public-site-header">
                <div class="public-header-inner">
                    <a class="public-brand" href="{{ route('home') }}">
                        <span class="seal-crop public-seal">
                            <img src="{{ asset('images/tomas-oppus-seal.png') }}" alt="Municipality of Tomas Oppus seal">
                        </span>
                        <span class="public-brand-copy">
                            @if($isHome)<small>Official Website of the</small>@endif
                            <strong>Municipality of Tomas Oppus</strong>
                            <em>Southern Leyte</em>
                        </span>
                    </a>
                    <nav class="public-nav" aria-label="Public navigation">
                        <a href="{{ route('home') }}" @if(request()->routeIs('home')) aria-current="page" @endif>Home</a>
                        <a href="{{ route('home') }}#about">{{ $isHome ? 'About' : 'How to register' }}</a>
                        @auth
                            <a class="public-login-link" href="{{ route('dashboard') }}">Dashboard</a>
                        @else
                            <a href="{{ route('services') }}" @if(request()->routeIs('services')) aria-current="page" @endif>Services</a>
                            <a class="public-login-link" href="{{ route('login') }}" @if(request()->routeIs('login')) aria-current="page" @endif>Login</a>
                            <a class="public-register-link" href="{{ route('register') }}" @if(request()->routeIs('register')) aria-current="page" @endif>Register</a>
                        @endauth
                    </nav>
                </div>
            </header>
            <main class="public-content" id="main-content" tabindex="-1">
                @yield('content')
            </main>
            <footer class="public-footer">
                @if($isHome)
                    <div class="public-footer-main">
                        <div class="public-footer-brand">
                            <span class="seal-crop footer-seal"><img src="{{ asset('images/tomas-oppus-seal.png') }}" alt=""></span>
                            <div><strong>Municipal Government of Tomas Oppus</strong><span>Serving the people through accessible and responsible digital governance.</span></div>
                        </div>
                        <div class="public-footer-meta">
                            <strong>Registry of Barangay Inhabitants Management</strong>
                            <span>Authorized public service portal · Municipality of Tomas Oppus</span>
                        </div>
                    </div>
                @endif
                <div class="public-footer-bottom">
                    <span>© {{ now()->year }} Municipality of Tomas Oppus{{ $isHome ? '. All rights reserved.' : '' }}</span>
                    <span>Southern Leyte, Philippines</span>
                </div>
            </footer>
        </div>
    @else
        <div class="app-shell">
            <aside class="app-sidebar bg-blue-950 text-white" id="app-sidebar" aria-label="Main navigation">
                <button class="sidebar-close-button" type="button" aria-label="Close navigation" data-sidebar-close><x-app-icon name="close" /></button>
                <a class="app-brand" href="{{ route('dashboard') }}">
                    <span class="seal-crop app-brand-seal">
                        <img src="{{ asset('images/tomas-oppus-seal.png') }}" alt="Municipality of Tomas Oppus seal">
                    </span>
                    <span>
                        <small>Municipality of</small>
                        <strong>Tomas Oppus</strong>
                        <em>RBIM System</em>
                    </span>
                </a>
                @include('layouts.navigation')
                <div class="sidebar-spacer"></div>
            </aside>
            <button class="sidebar-backdrop" type="button" aria-label="Close navigation" data-sidebar-close></button>
            <div class="app-main min-w-0 bg-slate-50">
                <header class="app-header border-b border-slate-200 bg-white">
                    <div class="app-header-primary">
                        <button class="desktop-sidebar-button" type="button" aria-label="Collapse navigation" aria-controls="app-sidebar" aria-expanded="true" data-sidebar-collapse>
                            <x-app-icon name="menu" />
                        </button>
                        <button class="mobile-menu-button" type="button" aria-label="Open navigation" aria-controls="app-sidebar" aria-expanded="false" data-sidebar-toggle>
                            <x-app-icon name="menu" />
                        </button>
                        <div class="portal-header-identity"><strong>{{ auth()->user()->hasRole(App\Models\User::ROLE_MUNICIPAL_LGU) ? 'Municipal administrator' : auth()->user()->roleLabel() }}</strong>@if(auth()->user()->barangay)<span>Barangay {{ auth()->user()->barangay->name }}</span>@endif</div>
                    </div>
                    <div class="app-header-meta">
                        <time class="header-date" data-ph-header-date aria-label="Device local date and time"></time>
                        @if(auth()->user()->hasAnyRole([App\Models\User::ROLE_BARANGAY, App\Models\User::ROLE_MUNICIPAL_LGU]))
                            <a class="header-user profile-navigation-trigger" href="{{ route('profile.edit') }}" title="Profile Info" aria-label="Profile Info: {{ auth()->user()->name }}" @if(request()->routeIs('profile.*')) aria-current="page" @endif>
                                <span class="profile-navigation-avatar" aria-hidden="true">{{ str(auth()->user()->name)->substr(0, 1)->upper() }}</span>
                                <span class="profile-navigation-copy"><span class="profile-navigation-name">{{ auth()->user()->name }}</span></span>
                                <x-app-icon name="arrow-right" class="profile-navigation-arrow" />
                            </a>
                        @else
                            <span class="header-user">{{ auth()->user()->name }}</span>
                        @endif
                        <form class="header-logout" method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" aria-label="Sign out" title="Sign out"><x-app-icon name="logout" /><span>Sign out</span></button>
                        </form>
                    </div>
                </header>
                <main class="app-content min-w-0" id="main-content" tabindex="-1">
                    @yield('content')
                </main>
                <footer class="app-footer @hasSection('footer-reminder') app-footer-with-reminder @endif">
                    @yield('footer-reminder')
                    <span>© {{ now()->year }} Municipal Government of Tomas Oppus</span>
                </footer>
            </div>
        </div>
        @include('assistant.widget')
    @endif
    @stack('scripts')
    <script src="{{ asset('js/workspace-ui.js') }}?v={{ filemtime(public_path('js/workspace-ui.js')) }}" defer></script>
    @if(!$usesPublicLayout)
        <script src="{{ asset('js/philippine-clock.js') }}?v={{ filemtime(public_path('js/philippine-clock.js')) }}" defer></script>
        <script>
            (() => {
                const body = document.body;
                const toggle = document.querySelector('[data-sidebar-toggle]');
                const closeButtons = document.querySelectorAll('[data-sidebar-close]');
                const collapse = document.querySelector('[data-sidebar-collapse]');
                const sidebar = document.getElementById('app-sidebar');
                const workspace = document.querySelector('.app-main');
                const syncCollapse = () => {
                    const collapsed = body.classList.contains('sidebar-collapsed');
                    collapse?.setAttribute('aria-expanded', String(!collapsed));
                    collapse?.setAttribute('aria-label', collapsed ? 'Expand navigation' : 'Collapse navigation');
                };
                try {
                    const saved = localStorage.getItem('rbim.sidebar.collapsed');
                    if (saved !== null) body.classList.toggle('sidebar-collapsed', saved === 'true');
                } catch (_) {}
                syncCollapse();
                const pageTitle = document.querySelector('#main-content h1')?.textContent.trim();
                if (pageTitle) {
                    document.title = `${pageTitle} | RBIM · Tomas Oppus`;
                }
                document.querySelectorAll('.side-nav a').forEach((link) => {
                    link.setAttribute('aria-label', link.textContent.trim());
                    link.title = link.textContent.trim();
                    if (link.classList.contains('active') && !link.hasAttribute('aria-current')) link.setAttribute('aria-current', 'page');
                });
                const setOpen = (open) => {
                    const wasOpen = body.classList.contains('sidebar-is-open');
                    body.classList.toggle('sidebar-is-open', open);
                    toggle?.setAttribute('aria-expanded', String(open));
                    sidebar.inert = window.innerWidth <= 960 && !open;
                    workspace.inert = open && window.innerWidth <= 960;
                    if (open) sidebar.querySelector('a')?.focus();
                    else if (wasOpen) toggle?.focus();
                };
                toggle?.addEventListener('click', () => setOpen(!body.classList.contains('sidebar-is-open')));
                collapse?.addEventListener('click', () => {
                    const isCollapsed = body.classList.toggle('sidebar-collapsed');
                    syncCollapse();
                    try { localStorage.setItem('rbim.sidebar.collapsed', String(isCollapsed)); } catch (_) {}
                });
                closeButtons.forEach(button => button.addEventListener('click', () => setOpen(false)));
                document.addEventListener('keydown', (event) => {
                    if (event.key === 'Escape' && body.classList.contains('sidebar-is-open')) setOpen(false);
                });
                document.addEventListener('keydown', (event) => {
                    if (event.key !== 'Tab' || !body.classList.contains('sidebar-is-open')) return;
                    const items = [...sidebar.querySelectorAll('a,button')].filter(el => el.getClientRects().length && !el.disabled);
                    const first = items[0], last = items[items.length - 1];
                    if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
                    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
                });
                const syncViewport = () => {
                    if (window.innerWidth > 960) setOpen(false);
                    else sidebar.inert = !body.classList.contains('sidebar-is-open');
                };
                window.addEventListener('resize', syncViewport);
                syncViewport();
            })();
        </script>
    @endif
<script>
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', function () {
            navigator.serviceWorker
                .register('/service-worker.js?v={{ filemtime(public_path('service-worker.js')) }}')
                .then(function (registration) {
                    console.log(
                        'Service Worker registered:',
                        registration.scope
                    );
                })
                .catch(function (error) {
                    console.error(
                        'Service Worker registration failed:',
                        error
                    );
                });
        });
    }
</script>
</body>
</html>
