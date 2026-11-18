<x-layout title="Billetera">
<div class="demo-shell" x-data="{ name: '', message: '' }">
    <header class="topbar member-mainnet-topbar">
        <a href="{{ route('wallet.testnet') }}" class="brand"><x-brand section="Billetera · Testnet" /></a>
        <nav class="top-tools" aria-label="Billetera Testnet">
            <span class="pill blue">Testnet</span>
            @if(auth()->user()->role === 'ADMIN')<a class="pill" href="{{ route('admin') }}">Administración</a>@endif
            <form method="post" action="{{ route('access.store') }}">@csrf<input type="hidden" name="action" value="logout"><x-button variant="ghost" type="submit"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>Cerrar sesión</x-button></form>
        </nav>
    </header>

    <main class="workspace" style="max-width:1000px">
        <div class="heading"><div><h1>Activa tu billetera</h1><p style="overflow-wrap:anywhere">{{ auth()->user()->username }}</p></div><a href="{{ route('wallet.testnet') }}" data-slot="button" style="display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:42px;padding:9px 16px;border:1px solid #c99cdd;border-radius:999px;text-decoration:none"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11a8.1 8.1 0 0 0-15.5-2M4 4v5h5"/><path d="M4 13a8.1 8.1 0 0 0 15.5 2M20 20v-5h-5"/></svg>Actualizar</a></div>

        <div class="notice"><svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 7V6a2 2 0 0 0-2-2H5a3 3 0 0 0 0 6h15v8a2 2 0 0 1-2 2H5a3 3 0 0 1-3-3V7"/><path d="M16 14h.01"/></svg><span><b>Base Sepolia · tokens de prueba.</b> No envíes fondos reales desde Bitso u otro exchange a esta billetera.</span></div>
        <p class="error" role="alert" x-show="message" x-text="message" x-cloak style="margin-bottom:20px"></p>

        <section class="panel">
            <div class="panel-heading"><h2>Registro de prueba</h2></div>
            <div class="panel-body"><p>Tu billetera quedará vinculada a la cuenta con la que iniciaste sesión. Se creará sin saldo.</p>
                <form class="form" x-on:submit.prevent="message='La conexión de Circle Testnet todavía debe configurarse en Laravel antes de crear esta billetera.'">
                    <label for="portal-name">Nombre para tu cuenta</label>
                    <input id="portal-name" x-model="name" maxlength="60" required autocomplete="name">
                    <button data-slot="button" class="business-primary" type="submit">Crear mi billetera de prueba</button>
                    <p class="micro">La misma cuenta conserva su billetera al volver a entrar. Esta pantalla no vincula billeteras de otras personas por nombre.</p>
                </form>
            </div>
        </section>
    </main>
</div>
</x-layout>
