<x-layout title="Reservas de envíos">
<x-admin-header section="Reservas de envíos" />
<main class="workspace">
    <div class="heading"><div><div class="mainnet-label">OPERACIÓN DE FERIA</div><h1>Reservas de envíos</h1><p>Últimos 50 importes apartados al preparar transferencias. Esta pantalla es de solo lectura.</p></div><a class="pill blue" href="{{ route('admin.reservations') }}">Actualizar</a></div>
    @if($rows->isEmpty())<div class="empty"><h3>Aún no hay reservas</h3><p>El primer envío preparado aparecerá aquí.</p></div>@else
    <div class="table-wrap" role="region" aria-label="Reservas recientes" tabindex="0"><table class="data-table" style="width:100%"><thead><tr><th>Creación</th><th>Usuario</th><th>Red</th><th>Importe apartado</th><th>Estado</th><th>Referencia</th></tr></thead><tbody>
    @foreach($rows as $row)<tr><td>{{ $row->created_at }}</td><td>{{ $row->username ? '@'.$row->username : 'Tesorería' }}</td><td>{{ $row->network==='ETH' ? 'Ethereum' : 'Base' }}</td><td>{{ rtrim(rtrim((string) $row->amount, '0'), '.') }} {{ $row->asset }}</td><td><span class="pill {{ in_array($row->state,['SETTLED','RELEASED']) ? 'good' : 'wait' }}">{{ $row->state }}</span><small style="display:block">{{ $row->closed_at ? 'Cierre: '.$row->closed_at : 'Vence: '.$row->expires_at }}</small></td><td><code class="mono">{{ $row->transfer_id }}</code></td></tr>@endforeach
    </tbody></table></div>@endif
</main>
</x-layout>
