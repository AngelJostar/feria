<x-layout title="Circle Testnet">
<x-admin-header section="Circle Testnet" />
<main class="workspace mainnet-space">
    <div class="heading"><div><div class="mainnet-label">TESTNET · SIN VALOR REAL</div><h1>Circle · Base Sepolia</h1><p>Credenciales y billeteras completamente separadas de Mainnet.</p></div><span class="pill {{ $connection ? 'good' : 'wait' }}">{{ $connection ? 'Conectada' : 'Por conectar' }}</span></div>
    <div class="mainnet-banner">Usa exclusivamente una API Key TEST_API_KEY y el Entity Secret del entorno Sandbox. Nunca pegues credenciales Mainnet aquí.</div>
    @if(session('notice'))<p class="mainnet-success" role="status">{{ session('notice') }}</p>@endif
    @if($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
    <section class="panel" style="max-width:760px"><div class="panel-heading"><h2>Conexión Testnet</h2></div><div class="panel-body mainnet-form">
        @if($connection)
        <p>Conexión verificada. Última comprobación: {{ \Illuminate\Support\Carbon::parse($connection->verified_at)->timezone('America/Mexico_City')->format('d/m/Y H:i') }} · CDMX</p>
        <form method="post" action="{{ route('admin.testnet.check') }}">@csrf<x-button type="submit">Comprobar conexión</x-button></form>
        <p class="micro">Las credenciales no pueden sustituirse después de comenzar la creación de billeteras.</p>
        @else
        <form method="post" action="{{ route('admin.testnet.store') }}" autocomplete="off" class="mainnet-form">@csrf
            <label for="testnet-key">API Key de Testnet</label><x-input id="testnet-key" name="apiKey" type="password" autocomplete="off" required maxlength="1024" placeholder="TEST_API_KEY:…" />
            <label for="testnet-secret">Entity Secret de Testnet</label><x-input id="testnet-secret" name="entitySecret" type="password" autocomplete="off" required minlength="64" maxlength="64" placeholder="64 caracteres hexadecimales" />
            <p class="micro">El secreto se cifra en Laravel y nunca se entrega a la aplicación móvil.</p>
            <x-button type="submit">Verificar y guardar Testnet</x-button>
        </form>
        @endif
    </div></section>
</main>
</x-layout>
