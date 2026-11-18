<x-layout title="Usuarios"><x-admin-header section="Usuarios" />
<main class="workspace"><div class="heading"><div><h1>Usuarios de Feria</h1><p>Cuentas registradas en esta instalación.</p></div><a class="pill blue" href="{{ route('login',['mode'=>'register']) }}">Crear cuenta de Feria</a></div>
<section class="panel table-wrap"><table class="data-table w-full"><thead><tr><th>Nombre</th><th>Usuario</th><th>Permiso</th><th>Registro · CDMX</th></tr></thead><tbody>
@foreach($accounts as $account)<tr><td>{{ $account->name }}</td><td>{{ '@'.$account->username }}</td><td><span class="pill">{{ $account->role === 'ADMIN' ? 'Administración' : 'Cliente' }}</span></td><td>{{ \Illuminate\Support\Carbon::parse($account->created_at)->timezone('America/Mexico_City')->format('d/m/Y H:i') }}</td></tr>@endforeach
</tbody></table></section><div style="margin-top:24px">{{ $accounts->links() }}</div></main>
</x-layout>
