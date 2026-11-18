<x-layout title="Billetera">
<div class="demo-shell" x-data="feriaWallet">
<header class="topbar member-mainnet-topbar">
    <a href="{{ route('wallet.mainnet') }}" class="brand"><x-brand section="Billetera"/></a>
    <nav class="top-tools">
        @if(auth()->user()->role==='ADMIN')<a class="pill blue" href="{{ route('admin') }}">Tesorería</a>@endif
        <a class="pill" href="{{ route('wallet.testnet') }}">Testnet</a>
        <form method="post" action="{{ route('access.store') }}">@csrf<input type="hidden" name="action" value="logout"><x-button variant="ghost" type="submit"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>Cerrar sesión</x-button></form>
    </nav>
</header>

<main class="workspace mainnet-space" style="max-width:1100px">
    <div class="heading"><div><div class="mainnet-label">MAINNET · FONDOS REALES</div><h1 x-text="data?.linked ? 'Hola, {{ addslashes(auth()->user()->name) }}' : 'Crea tu billetera individual'">Crea tu billetera individual</h1><p style="overflow-wrap:anywhere">{{ auth()->user()->username }}</p></div><span class="pill blue">Base · USDC</span></div>

    <div class="mainnet-banner">Esta billetera recibe USDC y ETH por la red Base Mainnet. Tiene su propia dirección y saldo, separados de la tesorería y de las billeteras de prueba.</div>

    <section class="panel" aria-labelledby="bitcoin-mainnet-title" style="margin-bottom:20px">
        <div class="panel-heading"><h2 id="bitcoin-mainnet-title"><span aria-hidden="true">₿ </span>Bitcoin Mainnet · BTC</h2><span class="pill wait">Billetera pendiente</span></div>
        <div class="panel-body" style="color:#491553;font-size:.9375rem;line-height:1.65">
            <div role="status" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap"><strong>Conexión de Bitcoin pendiente</strong></div>
            <p style="margin:5px 0;color:#795083">La billetera para recibir y enviar BTC sigue pendiente de habilitación.</p>
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-top:8px">
                <button type="button" data-slot="button" class="inline-flex shrink-0 items-center justify-center gap-2 rounded-md text-sm font-medium whitespace-nowrap transition-all outline-none h-9 px-4 py-2 hover:bg-accent hover:text-accent-foreground"><svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/></svg>Consultar estado</button>
                @if(auth()->user()->role==='ADMIN')<a href="{{ route('admin.catalog') }}" class="pill blue">Conectar billetera Bitcoin</a>@endif
            </div>
        </div>
    </section>

    @if(auth()->user()->role==='ADMIN')
    <section class="panel panel-body" style="margin-bottom:20px"><h2>Continuar las pruebas</h2><p style="margin:12px 0">Usa la tesorería para probar nuevos envíos mientras se revisa la solicitud de esta billetera. Cada origen conserva su propio saldo e historial.</p><a class="pill blue" href="{{ route('admin.mainnet-transfers') }}">Abrir pruebas desde Tesorería</a></section>
    @endif

    <p role="alert" class="error" x-show="error" x-text="error" x-cloak></p>
    <p role="status" class="mainnet-success" x-show="notice" x-text="notice" x-cloak></p>
    <section class="panel panel-body" x-show="!data" x-cloak><p x-text="busy?'Cargando tu cuenta…':'No se pudo cargar tu cuenta.'"></p><button type="button" data-slot="button" class="business-primary" style="margin-top:14px" x-show="!busy" x-on:click="load()">Reintentar</button></section>

    <template x-if="data && !data.linked"><section class="panel">
        <div class="panel-heading"><h2 x-text="data.onboarding==='pending'?'Completa la creación de tu billetera':'Registro en Mainnet'">Registro en Mainnet</h2><svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 7V6a2 2 0 0 0-2-2H5a3 3 0 0 0 0 6h15v8a2 2 0 0 1-2 2H5a3 3 0 0 1-3-3V7"/><path d="M16 13h4"/></svg></div>
        <div class="panel-body"><p>Al registrarte se creará una billetera administrada por Feria con Circle, vinculada a la cuenta con la que iniciaste sesión.</p>
            <form class="mainnet-form" @submit.prevent="provision" style="margin-top:20px">
                <p x-show="data.onboarding==='review'" role="alert">La solicitud pendiente necesita revisión en Circle. Conserva la misma referencia.</p>
                <label for="mainnet-member-name">Nombre para tu cuenta</label><input id="mainnet-member-name" value="{{ auth()->user()->name }}" maxlength="60" required autocomplete="name" :disabled="busy || data.onboarding==='pending'">
                <label class="mainnet-consent"><input type="checkbox" x-model="consent" required :disabled="busy || data.onboarding==='review'"><span>Quiero crear mi billetera en <strong>Base Mainnet</strong>. La creación no envía fondos.</span></label>
                <button data-slot="button" class="business-primary" :disabled="busy || !consent || data.onboarding==='review'"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 7V6a2 2 0 0 0-2-2H5a3 3 0 0 0 0 6h15v8a2 2 0 0 1-2 2H5a3 3 0 0 1-3-3V7"/><path d="M16 14h.01"/></svg><span x-text="busy?'Creando y verificando…':data.onboarding==='pending'?'Reanudar la misma creación':'Crear mi billetera en Mainnet'">Crear mi billetera en Mainnet</span></button>
                <p class="micro">Tu cuenta conserva la misma billetera al volver a entrar. Si la conexión se interrumpe, reanuda la misma creación desde aquí.</p>
            </form>
        </div>
    </section></template>

    <template x-if="data?.linked"><div>
        <div class="op-grid">
            <section class="panel"><div class="panel-heading"><h2>Mi saldo</h2><span class="pill blue">Última lectura</span></div><div class="panel-body"><div class="mainnet-balance"><span>Último saldo USDC consultado</span><div><strong x-text="data.balance?.amount ?? '—'"></strong> <b>USDC</b></div><p class="mainnet-gas">ETH en Base para comisiones: <strong x-text="data.balance?.eth_amount == null ? 'No disponible' : data.balance.eth_amount+' ETH'"></strong></p></div><p class="micro" x-text="data.balance?'Consulta: '+date(data.balance.checked_at)+' · CDMX':'Todavía no se ha consultado el saldo.'"></p><button data-slot="button" class="business-primary" @click="refreshBalance" :disabled="busy" x-text="busy?'Consultando…':'Actualizar saldo'"></button><p class="micro">Un saldo no disponible no equivale a cero.</p></div></section>
            <section class="panel"><div class="panel-heading"><h2>Recibir USDC o ETH</h2><svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3v14M5 10l7 7 7-7"/></svg></div><div class="panel-body"><div class="mainnet-address" style="margin-top:0"><span class="pill blue">Red: Base Mainnet</span><code x-text="data.wallet.address"></code><button data-slot="button" class="business-primary" @click="copy">Copiar dirección</button></div><p class="micro" style="margin-top:16px">Usa esta misma dirección para USDC o ETH en Base. Verifica la red y el importe antes de enviar.</p><a class="mainnet-explorer" :href="'https://basescan.org/address/'+data.wallet.address" target="_blank" rel="noopener noreferrer">Ver movimientos en BaseScan</a></div></section>
        </div>
        <section class="panel panel-body" style="margin-top:24px"><h2>Movimientos registrados</h2><p class="micro">Historial disponible en Feria. Actualizar saldo consulta los balances; no descarga movimientos nuevos.</p><p x-show="!data.history.length">Todavía no hay movimientos registrados.</p><template x-for="row in data.history" :key="row.circle_id"><div class="business-order"><span><strong x-text="(row.direction==='INBOUND'?'Recibido':'Enviado')+' · '+row.amount+' '+row.asset"></strong><small x-text="date(row.created_at)"></small></span><span x-text="row.state"></span></div></template></section>
    </div></template>
</main>
</div>
</x-layout>
