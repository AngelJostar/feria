<x-layout title="Pruebas de envío Mainnet">
<x-admin-header section="Tesorería" />
<main class="workspace mainnet-space">
    <div class="heading"><div><div class="mainnet-label">MAINNET · FONDOS REALES</div><h1>Pruebas de transferencias</h1><p>Continúa las pruebas desde la tesorería que utilizaste para enviar a Bitso.</p></div><span class="pill wait">Solo administración</span></div>
    <div class="mainnet-banner">Base Mainnet · USDC real. Verifica la red Base al enviar desde Bitso. Base Sepolia es una red de pruebas.</div>

    <section class="panel" style="margin-bottom:20px">
        <div class="panel-heading"><h2>Una nueva prueba desde Tesorería</h2><span class="pill blue">Base Mainnet</span></div>
        <div class="panel-body mainnet-guide">
            <p><strong>Origen: Tesorería.</strong> Esta sección usa su dirección, sus fondos y sus solicitudes. La operación pendiente de tu billetera individual se conserva en Billetera y no bloquea este origen.</p>
            <ol>
                <li>Revisa los saldos USDC y ETH que se cargan abajo.</li>
                <li>Pega la dirección de recepción de USDC en Base y escribe el importe.</li>
                <li>Pulsa <strong>Revisar envío</strong> y confirma cuando hayas revisado el resumen.</li>
                <li>Consulta el estado y el enlace a BaseScan en Solicitudes de envío.</li>
            </ol>
            <p class="micro">Son fondos reales. Hasta 1 USDC por envío; para Bitso, revisa primero el mínimo de depósito. Esta prueba valida Tesorería → destinatario; el envío desde la billetera individual sigue en revisión.</p>
            <a href="#prueba-envio" class="pill blue">Ir al formulario de envío</a>
        </div>
    </section>

    @if(session('notice'))<p class="mainnet-success" role="status">{{ session('notice') }}</p>@endif
    @if($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif

    <div class="connection-grid" style="grid-template-columns:minmax(0, 1fr)">
        <section class="panel">
            <div class="panel-heading"><div class="provider-head"><div class="provider-logo">$</div><div><h2>Circle · Base Mainnet</h2><p>USDC · Tesorería</p></div></div><span class="pill {{ $wallet ? 'good' : 'wait' }}">{{ $wallet ? 'Verificada' : ($connection ? 'Conectada' : 'Por conectar') }}</span></div>
            <div class="panel-body" x-data="{ editing: @js(!$connection), busy: false }">
                @if($connection)
                <div x-show="!editing" class="mainnet-form">
                    <h3>Conexión de Mainnet verificada</h3>
                    <p class="micro">Última comprobación: {{ \Illuminate\Support\Carbon::parse($connection->verified_at)->timezone('America/Mexico_City')->format('d/m/Y H:i') }} · CDMX</p>
                    <form method="post" action="{{ route('admin.circle.check') }}" x-on:submit="busy=true">@csrf<x-button type="submit" x-bind:disabled="busy">Comprobar conexión</x-button></form>
                    @if(!$treasury['started'])<x-button variant="ghost" x-on:click="editing=true">Corregir credenciales</x-button>@endif
                    @include('admin.treasury-wallet')
                </div>
                @endif
                <form method="post" action="{{ route('admin.circle.configure') }}" autocomplete="off" class="mainnet-form" x-show="editing" @if($connection) x-cloak @endif x-on:submit="busy=true">
                    @csrf
                    <h3>1. Conectar Mainnet</h3><p>Introduce la API Key completa de Mainnet y el Entity Secret original registrado en ese entorno. Se guardan cifrados en el servidor privado.</p>
                    <label for="mainnet-key">API Key de Mainnet</label><x-input id="mainnet-key" name="apiKey" type="password" autocomplete="off" spellcheck="false" autocapitalize="none" required maxlength="1024" placeholder="LIVE_API_KEY:…" />
                    <label for="mainnet-secret">Entity Secret de Mainnet</label><x-input id="mainnet-secret" name="entitySecret" type="password" autocomplete="off" spellcheck="false" autocapitalize="none" required minlength="64" maxlength="64" placeholder="64 caracteres hexadecimales" />
                    <p class="micro">Usa el secreto original, no el ciphertext. Guarda el Recovery File por separado; no lo cargues aquí.</p>
                    <x-button type="submit" x-bind:disabled="busy" x-text="busy ? 'Verificando…' : 'Verificar y guardar Mainnet'">Verificar y guardar Mainnet</x-button>
                </form>
            </div>
        </section>
    </div>

    @if($wallet)
    <div id="prueba-envio" style="margin-top:24px">
        <section class="panel"><div class="panel-heading"><div><h2>Enviar USDC</h2><p>Desde Tesorería · Base Mainnet</p></div><span class="pill wait">Piloto · máx. 1 USDC</span></div><div class="panel-body">
            <div class="reconcile-row"><span>Dirección de origen</span><strong class="mono">{{ $wallet->address }}</strong></div>
            <div class="reconcile-row"><span>USDC disponible</span><strong>{{ $wallet->amount ?? 'Sin consultar' }}</strong></div>
            <div class="reconcile-row"><span>ETH para comisión</span><strong>{{ $wallet->eth_amount ?? 'Sin consultar' }}</strong></div>
            <form method="post" action="{{ route('admin.mainnet-transfers.store') }}">@csrf<input type="hidden" name="action" value="balance"><x-button type="submit" variant="outline">Actualizar saldo</x-button></form>
            @if(!$catalogEnabled)<p class="guide-warning" style="margin-top:18px">USDC · Base Mainnet sigue en borrador. Habilítalo en Activos y redes cuando la operación esté autorizada.</p>@elseif(!$balanceFresh)<p class="guide-warning" style="margin-top:18px">Actualiza el saldo para preparar un envío.</p>@else
                <form method="post" action="{{ route('admin.mainnet-transfers.store') }}" class="field-stack">@csrf
                    <input type="hidden" name="action" value="prepare"><input type="hidden" name="id" value="{{ (string) Str::uuid() }}">
                    <label>Dirección de destino en Base<x-input name="destination" required pattern="0x[a-fA-F0-9]{40}" maxlength="42" placeholder="0x…" autocomplete="off" /></label>
                    <p class="micro">Si envías a Bitso, copia la dirección de <strong>Depositar USDC → Base</strong> dentro de tu cuenta. Comprueba su mínimo de depósito.</p>
                    <label>Importe en USDC<x-input name="amount" required inputmode="decimal" placeholder="0.1" /></label>
                    <p class="micro">De 0.000001 a 1 USDC por envío. Preparar el envío no mueve fondos.</p>
                    <x-button type="submit">Revisar envío</x-button>
                </form>
            @endif
        </div></section>

        @if($transfers->isNotEmpty())
        <div class="section-head"><div><h2>Solicitudes de envío</h2><p>Últimas 50 solicitudes. Los borradores todavía no se enviaron. “Completada” indica la confirmación final reportada por Circle.</p></div></div>
        @foreach($transfers as $transfer)
            @php($amount = rtrim(rtrim((string) $transfer->amount, '0'), '.'))
            <article class="pending-card"><div><div class="pending-title">{{ $amount }} USDC <span class="pill {{ $transfer->state==='COMPLETE' ? 'good' : 'wait' }}">{{ $transfer->state }}</span></div><p class="cell-sub">Destino</p><code class="mono">{{ $transfer->destination }}</code><p class="micro">Referencia: {{ $transfer->id }} @if($transfer->tx_hash) · {{ $transfer->tx_hash }} @endif</p></div>
                <div class="pending-actions">
                @if($transfer->state==='DRAFT')
                    <form method="post" action="{{ route('admin.mainnet-transfers.store') }}" class="field-stack">@csrf<input type="hidden" name="action" value="submit"><input type="hidden" name="id" value="{{ $transfer->id }}"><input type="hidden" name="confirmNetwork" value="BASE"><input type="hidden" name="confirmDestination" value="{{ $transfer->destination }}"><input type="hidden" name="confirmAmount" value="{{ $amount }}"><label><input type="checkbox" name="confirmRealTransfer" value="1" required> Confirmo este envío real por Base.</label><x-button type="submit">Confirmar y enviar {{ $amount }} USDC</x-button></form>
                    <form method="post" action="{{ route('admin.mainnet-transfers.store') }}">@csrf<input type="hidden" name="action" value="discard"><input type="hidden" name="id" value="{{ $transfer->id }}"><x-button type="submit" variant="outline">Descartar</x-button></form>
                @elseif(!in_array($transfer->state, \App\Services\MainnetTransfers::TERMINAL, true))
                    <form method="post" action="{{ route('admin.mainnet-transfers.store') }}">@csrf<input type="hidden" name="action" value="refresh"><input type="hidden" name="id" value="{{ $transfer->id }}"><x-button type="submit" variant="outline">Actualizar resultado</x-button></form>
                @endif
                </div>
            </article>
        @endforeach
        @endif
    </div>
    @endif
</main>
</x-layout>
