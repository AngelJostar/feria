<x-layout title="Billetera">
<div class="demo-shell business-shell">
    <header class="topbar"><x-brand section="Negocios"/><a href="{{ route('admin') }}">Administración</a></header>
    <main class="business-workspace">
        <h1>Mis negocios</h1>
        <p>Una cuenta y una billetera propia para cada negocio.</p>

        @foreach($businesses as $business)
        <section class="business-intro" style="margin-top:20px">
            <h2>{{ $business->name }}</h2>
            <p>{{ '@'.$business->username }}</p>
            <p>{{ $business->address ? 'Billetera vinculada · Base Mainnet' : 'Billetera por vincular' }}</p>
            <p>Tienda por conectar</p>
            <form method="post" action="{{ route('admin.business.enter',$business->account_id) }}">@csrf<button type="submit" class="business-primary" data-slot="button">Entrar a {{ $business->name }}</button></form>
        </section>
        @endforeach

        <p class="business-hint">Al entrar usarás la cuenta del negocio. Para volver a la administración, inicia sesión con tu cuenta administradora.</p>
    </main>
</div>
</x-layout>
