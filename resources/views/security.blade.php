<x-layout title="Seguridad">
@php($passwordMinimum = \App\Services\AccountPasswordPolicy::changeMinimum())
<div class="demo-shell">
<header class="topbar demo-topbar"><x-brand section="Seguridad" /><a class="pill blue" href="{{ auth()->user()->destination() }}"><x-icon name="arrow-left" size="15" />Volver a Feria</a></header>
<main class="feria-security-wrap"><section class="feria-security-card" aria-labelledby="security-title">
    <span class="demo-login-icon"><x-icon name="lock-keyhole" size="28" /></span>
    <h1 id="security-title">Protege tu cuenta</h1><p class="demo-intro">{{ auth()->user()->name }}, cambia tu contraseña de Feria.</p>
    <p class="feria-security-description">Al guardar, cerraremos todas las sesiones anteriores de esta cuenta y mantendremos abierta una nueva sesión en este navegador.</p>
    @if(session('passwordChanged'))<p class="feria-security-success" role="status"><x-icon name="shield-check" size="20" />Tu contraseña cambió. Las sesiones anteriores quedaron cerradas.</p>@endif
    @if($errors->any())<p class="demo-error" role="alert">{{ $errors->first() }}</p>@endif
    <form class="demo-login-form" method="post" action="{{ route('security.update') }}" x-data="{ busy: false }" x-on:submit="busy = true">
        @csrf
        <input type="text" name="username" autocomplete="username" value="{{ auth()->user()->username }}" readonly hidden>
        <div><label for="current-password">Contraseña actual</label><x-input id="current-password" name="currentPassword" type="password" autocomplete="current-password" maxlength="128" required /></div>
        <div><label for="new-password">Contraseña nueva</label><x-input id="new-password" name="newPassword" type="password" autocomplete="new-password" :minlength="$passwordMinimum" maxlength="128" required /></div>
        <div><label for="confirm-password">Confirma la contraseña nueva</label><x-input id="confirm-password" name="confirmPassword" type="password" autocomplete="new-password" :minlength="$passwordMinimum" maxlength="128" required /></div>
        <p class="customer-muted">Usa una contraseña de {{ $passwordMinimum }} a 128 caracteres.</p>
        <x-button type="submit" class="demo-enter" x-bind:disabled="busy" x-text="busy ? 'Guardando…' : 'Guardar contraseña'">Guardar contraseña</x-button>
    </form>
    <form method="post" action="{{ route('access.store') }}" class="feria-access-return">@csrf<input type="hidden" name="action" value="logout"><x-button variant="ghost" type="submit">Cerrar sesión</x-button></form>
</section></main></div>
</x-layout>
