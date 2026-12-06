<x-layout title="Acceso">
@php($passwordMinimum = \App\Services\AccountPasswordPolicy::registrationMinimum())
<div class="demo-shell" x-data="feriaAccess(@js($creating), @js($walletLink))">
    <header class="topbar demo-topbar"><x-brand section="Acceso" /></header>
    <main class="demo-login-wrap"><section class="demo-login-card">
        <x-button variant="ghost" class="feria-access-close" aria-label="Cerrar registro y volver al inicio" x-show="creating" x-cloak x-on:click="toggle()" x-bind:disabled="busy"><x-icon name="x" size="22" /></x-button>
        <span class="demo-login-icon"><span x-show="!creating"><x-icon name="lock-keyhole" size="28" /></span><span x-show="creating" x-cloak><x-icon name="user-plus" size="28" /></span></span>
        <h1 x-text="creating ? 'Tu Feria empieza aquí' : walletLink ? 'Vincula tu billetera' : 'Qué gusto verte'">{{ $creating ? 'Tu Feria empieza aquí' : 'Qué gusto verte' }}</h1>
        <p class="demo-intro" x-text="creating ? 'Elige tu @usuario. Después vincula tu billetera en Ethereum Mainnet para mandar y recibir USDT real.' : walletLink ? 'Entra a tu cuenta para crear o abrir tu billetera individual en Base Mainnet.' : 'Entra a tu cuenta de Feria.'">Entra a tu cuenta de Feria.</p>
        <form x-ref="form" method="post" action="{{ route('access.store') }}" x-on:submit.prevent="submit()" class="demo-login-form feria-access-form" x-bind:aria-busy="busy">
            @csrf
            <input type="hidden" name="action" x-bind:value="creating ? 'register' : 'login'" value="{{ $creating ? 'register' : 'login' }}">
            <input type="hidden" name="returnTo" value="{{ request('returnTo') === '/seguridad' ? '/seguridad' : '' }}">
            <div x-show="creating" @if(!$creating) x-cloak @endif><label for="feria-name">¿Cómo te llamas?</label><x-input id="feria-name" name="name" autocomplete="name" minlength="2" maxlength="60" x-bind:required="creating" x-bind:disabled="busy || !creating" placeholder="Tu nombre" /></div>
            <div><label for="feria-user" x-text="creating ? 'Tu usuario en Feria' : 'Usuario'">Usuario</label><x-input id="feria-user" name="username" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="25" required x-bind:disabled="busy" x-bind:placeholder="creating ? '@tuusuario' : 'Tu usuario'" placeholder="Tu usuario" /><small class="customer-muted" x-show="creating" x-cloak>3–24 letras, números o guion bajo. Empieza con una letra.</small></div>
            <div><label for="feria-password">Contraseña</label><div class="demo-password"><x-input id="feria-password" name="password" type="password" x-bind:type="show ? 'text' : 'password'" x-bind:autocomplete="creating ? 'new-password' : 'current-password'" x-bind:minlength="creating ? {{ $passwordMinimum }} : 1" maxlength="128" required x-bind:disabled="busy" /><x-button variant="ghost" x-on:click="show = !show" x-bind:aria-label="show ? 'Ocultar contraseña' : 'Mostrar contraseña'" x-bind:aria-pressed="show" x-bind:disabled="busy"><span x-show="!show"><x-icon name="eye" size="18" /></span><span x-show="show" x-cloak><x-icon name="eye-off" size="18" /></span></x-button></div><small class="customer-muted" x-show="creating" x-cloak>Al menos {{ $passwordMinimum }} caracteres.</small></div>
            <p class="demo-error" role="alert" x-show="error" x-text="error" x-cloak></p>
            @if($errors->any())<p class="demo-error" role="alert">{{ $errors->first() }}</p>@endif
            <div x-show="creating" @if(!$creating) x-cloak @endif>
                <input type="hidden" name="policyVersion" value="{{ config('feria.policy.version') }}">
                <div style="padding:14px;background:#f2edf8;border-radius:14px">
                    <label for="feria-policy" style="display:flex;align-items:flex-start;gap:10px;font-size:14px;line-height:1.5"><input id="feria-policy" name="policyAccepted" type="checkbox" value="1" x-bind:required="creating" x-bind:disabled="busy || !creating" style="margin-top:4px;width:18px;height:18px;flex-shrink:0"><span>Leí y acepto las <a href="{{ route('terms') }}" target="_blank" rel="noopener noreferrer" style="text-decoration:underline">condiciones de billetera y comisiones</a>.</span></label>
                    <p style="font-size:12px;line-height:1.5;margin-top:10px;color:#6a6675">Feria absorbe los costos propios de creación y recepción inicial. Aceptar no realiza compras ni cargos; cada operación requerirá tu confirmación.</p>
                </div>
            </div>
            <p class="demo-note" x-show="creating" x-cloak>Ethereum Mainnet · USDT real<br>Vincularás tu billetera en el siguiente paso. El fondeo se hace con USDT y ETH por la red Ethereum.</p>
            <x-button type="submit" class="demo-enter" x-bind:disabled="busy"><span x-text="busy ? (creating ? 'Creando tu cuenta…' : 'Entrando…') : creating ? 'Crear mi cuenta' : walletLink ? 'Entrar y continuar' : 'Entrar'">Entrar</span><span x-show="creating && !busy" x-cloak><x-icon name="arrow-right" size="18" /></span></x-button>
        </form>
        <x-button variant="ghost" class="feria-access-return" x-show="!walletLink" x-on:click="toggle()" x-bind:disabled="busy" x-text="creating ? 'Ya tengo cuenta · Entrar' : 'Crear una cuenta'">Crear una cuenta</x-button>
        <a class="demo-admin-link feria-access-return" href="{{ route('security') }}">Seguridad de mi cuenta</a>
        <p class="demo-login-foot"><x-icon name="shield-check" size="16" />Acceso privado a Feria</p>
    </section></main>
</div>
</x-layout>
