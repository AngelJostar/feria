@if($treasury['wallet'])
<h3>2. Tesorería creada en Base Mainnet</h3>
<div class="mainnet-address"><span class="pill blue">Base Mainnet · USDC y ETH</span><code>{{ $treasury['wallet']['address'] }}</code><button type="button" data-slot="button" class="pill" x-data="{copied:false}" x-on:click="navigator.clipboard.writeText(@js($treasury['wallet']['address'])).then(()=>copied=true).catch(()=>copied=false)" x-text="copied?'Dirección copiada':'Copiar dirección'"></button></div>
<a href="https://basescan.org/address/{{ $treasury['wallet']['address'] }}" target="_blank" rel="noopener noreferrer">Ver en BaseScan</a>
<div class="mainnet-balance"><span>Último saldo USDC consultado</span><div><strong>{{ $treasury['balance']['amount'] ?? '—' }}</strong> USDC</div><p>ETH para comisiones: {{ $treasury['balance']['eth'] ?? 'No disponible' }}</p></div>
@if($treasury['balance'])<p class="micro">Consulta: {{ \Carbon\Carbon::parse($treasury['balance']['checkedAt'])->timezone('America/Mexico_City')->format('d/m/Y H:i') }} · CDMX</p>@endif
<form method="post" action="{{ route('admin.circle.wallet') }}" x-on:submit="busy=true">@csrf<input type="hidden" name="action" value="balance"><x-button type="submit" x-bind:disabled="busy">Actualizar saldo</x-button></form>
@else
<h3>2. Crear y verificar tesorería</h3>
<p>Se creará una billetera EOA con su propia dirección en Base Mainnet.</p>
@foreach($treasury['pending'] as $pending)<p class="micro">Solicitud conservada: {{ $pending->request_id }}</p>@endforeach
<form method="post" action="{{ route('admin.circle.wallet') }}" class="mainnet-form" x-on:submit="busy=true">@csrf<input type="hidden" name="action" value="setup"><label class="mainnet-consent"><input type="checkbox" name="confirmNetwork" value="BASE" required><span>Confirmo la creación en Base Mainnet. Esta acción no envía fondos.</span></label><x-button type="submit" x-bind:disabled="busy">{{ $treasury['started'] ? 'Reanudar la misma creación' : 'Crear tesorería Mainnet' }}</x-button></form>
@endif
