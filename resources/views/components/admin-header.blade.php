@props(['section'=>'Administración'])
<header class="topbar member-mainnet-topbar">
    <x-brand :section="$section" />
    <nav class="top-tools" aria-label="Administración de Feria">
        <form method="post" action="{{ route('access.store') }}">@csrf<input type="hidden" name="action" value="logout"><button class="pill blue" type="submit">Cambiar cuenta</button></form>
        <a href="{{ route('admin.mainnet-transfers') }}" class="pill blue">Pruebas de envío</a>
        <a href="{{ route('wallet.mainnet') }}" class="pill blue">Billetera · Mainnet</a>
        <a href="{{ route('admin.businesses') }}" class="pill blue">Negocios</a>
        <a href="{{ route('admin.catalog') }}" class="pill">Activos y redes</a>
        <a href="{{ route('admin.mx-dollar') }}" class="pill blue" @if(request()->routeIs('admin.mx-dollar')) aria-current="page" @endif>{{ config('mx-dollar.project_symbol') }}</a>
        <a href="{{ route('admin.costs') }}" class="pill blue">Costos operativos</a>
        <a href="{{ route('admin.operational-security') }}" class="pill blue">Seguridad operativa</a>
        <a href="{{ route('admin.gas-treasuries') }}" class="pill blue">Tesorería de comisiones</a>
        <a href="{{ route('admin.lab') }}" class="pill">Laboratorio de pruebas</a>
        <a href="{{ route('admin.testnet') }}" class="pill">Circle Testnet</a>
        <form method="post" action="{{ route('access.store') }}">@csrf<input type="hidden" name="action" value="logout"><x-button variant="ghost" type="submit"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>Cerrar sesión</x-button></form>
    </nav>
</header>
