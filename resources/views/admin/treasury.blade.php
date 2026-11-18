<x-layout title="Administración">
<x-admin-header section="Tesorería" />
<main class="workspace mainnet-space">
    <div class="heading"><div><div class="mainnet-label">MAINNET · FONDOS REALES</div><h1>Tesorería USDC</h1><p>Tu billetera de tesorería en la red Base.</p></div><span class="pill wait">Solo administración</span></div>
    <div class="mainnet-banner">Base Mainnet · USDC real. Verifica la red Base al enviar desde Bitso. Base Sepolia es una red de pruebas.</div>
    @if(session('notice'))<p class="mainnet-success" role="status">{{ session('notice') }}</p>@endif
    @if($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
    <div class="connection-grid">
    <section class="panel">
        <div class="panel-heading"><div class="provider-head"><div class="provider-logo">$</div><div><h2>Circle · Base Mainnet</h2><p>USDC · Tesorería</p></div></div><span class="pill {{ $connection ? 'good' : 'wait' }}">{{ $connection ? 'Conectada' : 'Por conectar' }}</span></div>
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
    <aside class="side-stack">
        <section class="panel"><div class="panel-heading"><h2>Primera prueba desde Bitso</h2></div><div class="panel-body mainnet-guide"><ol><li>Crea y verifica la billetera en esta página.</li><li>En Bitso, selecciona enviar <strong>USDC</strong> por la red <strong>Base</strong>.</li><li>Pega la dirección completa de esta billetera. Revisa el importe mínimo, la comisión y cuánto llegará.</li><li>Después de enviar, guarda el hash de la transacción y pulsa <strong>Actualizar saldo</strong>.</li></ol><p>Si Bitso no ofrece Base para ese envío, detente y revisemos la red antes de continuar.</p></div></section>
        <section class="panel"><div class="panel-heading"><h2>Billeteras individuales</h2></div><div class="panel-body mainnet-guide"><p>Cada usuario de Feria tiene su propia billetera real, dirección, saldo e historial en Base Mainnet.</p><a href="{{ route('login',['mode'=>'register']) }}" class="pill blue">Crear cuenta de Feria</a><p>El fondeo se realiza directamente a la dirección de cada cuenta. Las billeteras de clientes conservan sus fondos separados de la tesorería.</p></div></section>
    </aside>
    </div>
</main>
</x-layout>
