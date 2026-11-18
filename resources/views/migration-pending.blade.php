<x-layout title="Billetera">
<header class="topbar demo-topbar"><x-brand /></header>
<main class="workspace"><section class="panel" style="padding:28px">
<h1>{{ auth()->user()->name }}, tu cuenta está lista</h1>
<p>La billetera de esta instalación está en proceso de adaptación. Los saldos y las operaciones financieras todavía no están disponibles.</p>
<a class="feria-access-return" href="{{ route('security') }}">Seguridad de mi cuenta</a>
<form method="post" action="{{ route('access.store') }}">@csrf<input type="hidden" name="action" value="logout"><x-button type="submit">Cerrar sesión</x-button></form>
</section></main>
</x-layout>
