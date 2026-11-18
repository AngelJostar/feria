<x-layout title="Operación multired">
<x-admin-header section="Multired" />
<main class="workspace">
    <div class="heading"><div><div class="mainnet-label">MAINNET · CONTROL DE REDES</div><h1>Más redes. La misma Feria.</h1><p>Estado operativo de billeteras reales en Base y Ethereum. Abrir esta pantalla no consulta Circle ni mueve fondos.</p></div><span class="pill blue">Solo lectura</span></div>
    <div class="stats">
        <div class="stat"><div class="stat-top"><span>Redes integradas</span></div><div class="stat-value">{{ $networks->count() }}</div><div class="stat-foot">Base y Ethereum Mainnet</div></div>
        <div class="stat"><div class="stat-top"><span>Billeteras vinculadas</span></div><div class="stat-value">{{ $networks->sum('accounts') }}</div><div class="stat-foot">Separadas por cuenta y red</div></div>
        <div class="stat"><div class="stat-top"><span>Saldos recientes</span></div><div class="stat-value">{{ $networks->sum('freshBalance') }}</div><div class="stat-foot">Consultados en los últimos 15 minutos</div></div>
        <div class="stat"><div class="stat-top"><span>Creaciones pendientes</span></div><div class="stat-value">{{ $networks->sum('pending') }}</div><div class="stat-foot">Conservan la misma referencia</div></div>
    </div>

    <div class="connection-grid">
    @foreach($networks as $network)
        <section class="panel">
            <div class="panel-heading"><div><h2>{{ $network['definition']['name'] }}</h2><p>{{ $network['definition']['asset'] }} + ETH para comisiones</p></div><span class="pill {{ $network['pair']?->state==='enabled' ? 'good' : 'wait' }}">{{ $network['pair']?->state ?? 'sin catálogo' }}</span></div>
            <div class="panel-body">
                <div class="reconcile-row"><span>Código del proveedor</span><strong>{{ $network['definition']['code'] }}</strong></div>
                <div class="reconcile-row"><span>Billeteras individuales</span><strong>{{ $network['accounts'] }}</strong></div>
                <div class="reconcile-row"><span>Con saldo consultado</span><strong>{{ $network['withBalance'] }}</strong></div>
                <div class="reconcile-row"><span>Lecturas recientes</span><strong>{{ $network['freshBalance'] }}</strong></div>
                <div class="reconcile-row"><span>Creaciones pendientes</span><strong>{{ $network['pending'] }}</strong></div>
                <hr style="margin:20px 0;border:0;border-top:1px solid #eadff0">
                <h3>Tesorería de comisión</h3>
                @if($network['gas'])
                    <p class="mono" style="overflow-wrap:anywhere;margin-top:10px">{{ $network['gas']->address }}</p>
                    <p class="micro">Saldo: {{ $network['gas']->amount ?? 'Sin consultar' }} ETH · Verificada {{ $network['gas']->verified_at }}</p>
                @else<p class="micro" style="margin-top:10px">Aún no se ha creado para esta red.</p>@endif
                <p class="micro">Política: versión {{ $network['policy']->policy_version ?? 0 }} · {{ ($network['policy']->paused ?? true) ? 'en pausa' : 'preparada' }}. Los adelantos automáticos permanecen deshabilitados.</p>
                @if($network['pair']?->notes)<p class="guide-warning" style="margin-top:18px">{{ $network['pair']->notes }}</p>@endif
                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:18px"><a class="pill blue" href="{{ route('admin.catalog') }}">Activos y redes</a><a class="pill blue" href="{{ route('admin.gas-treasuries') }}">Tesorería de comisiones</a><a class="pill blue" href="{{ route('wallet.mainnet') }}">Abrir billetera</a></div>
            </div>
        </section>
    @endforeach
    </div>
    <p class="guide-warning" style="margin-top:24px">Los fondos y operaciones de una red no se combinan con otra. Un puente entre redes no forma parte de esta etapa.</p>
</main>
</x-layout>
