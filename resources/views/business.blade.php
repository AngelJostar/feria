<x-layout title="Negocio">
<div class="demo-shell business-shell" x-data="feriaBusiness">
<header class="topbar member-mainnet-topbar"><x-brand section="Negocio"/><nav class="top-tools"><a class="pill blue" href="{{ route('wallet') }}">Mi billetera</a><a class="pill" href="{{ route('login') }}">Cambiar cuenta</a><form method="post" action="{{ route('access.store') }}">@csrf<input type="hidden" name="action" value="logout"><x-button type="submit" variant="ghost">Cerrar sesión</x-button></form></nav></header>
<main class="business-workspace">
<div class="business-greeting"><span class="business-eyebrow">TU NEGOCIO, EN FERIA</span><h1 x-text="data?.profile ? 'Hola, '+data.profile.name : 'Dale Feria a tu negocio'"></h1><p>Cobra desde tu propia cuenta y comparte un enlace.</p></div>
<p role="alert" class="error" x-show="error" x-text="error" x-cloak></p><p role="status" class="mainnet-success" x-show="notice" x-text="notice" x-cloak></p>
<template x-if="data && !data.profile"><section class="business-intro"><h2>Un cobro.<br>Una cuenta propia.</h2><p>Tu negocio recibe USDC en Base y USDT en Ethereum, en sus propias billeteras.</p><form class="business-form" @submit.prevent="profile"><label>Nombre del negocio<x-input x-model="name" required minlength="2" maxlength="60"/></label><button data-slot="button" class="business-primary" :disabled="busy">Abrir mi negocio</button></form><p class="business-hint">Usa una cuenta de Feria propia del negocio para separar tus cobros personales.</p></section></template>
<template x-if="data?.profile"><div>
<section class="business-summary"><p>Cobros recientes en esta red</p><strong x-text="data.orders.filter(o=>o.network===network).length"></strong><small>Consulta el estado de cada cobro; los pendientes no cuentan como pagados.</small></section>
<div class="business-toolbar"><label>Red<select class="feria-business-select" x-model="network" :disabled="busy || locked"><option value="base-mainnet">Base Mainnet · USDC</option><option value="ethereum-mainnet">Ethereum Mainnet · USDT</option></select></label><button data-slot="button" class="business-primary" @click="openCreate" :disabled="busy">Crear cobro</button></div>
<p class="business-hint" x-show="!data.wallets.find(w=>w.network===network)?.linked">Vincula la billetera propia de tu negocio para cobrar en esta red. <a href="{{ route('wallet') }}">Ver mi billetera</a></p>
<section class="business-orders"><div class="business-section-head"><h2>Cobros recientes</h2><button data-slot="button" @click="refresh" :disabled="busy">Actualizar cobros</button></div>
<template x-for="order in data.orders.filter(o=>o.network===network)" :key="order.id"><button type="button" class="business-order" @click="selected=order; $refs.order.showModal()"><span class="business-order-info"><strong x-text="order.concept"></strong><small x-text="order.amount+' '+order.asset"></small></span><span class="business-status" :class="order.state.toLowerCase()" x-text="labels[order.state]"></span></button></template>
<div class="business-empty" x-show="!data.orders.filter(o=>o.network===network).length"><h3>Tu primer cobro empieza aquí</h3><p>Crea el monto, comparte el enlace y sigue el pago.</p></div>
</section><p class="business-hint">Los enlaces funcionan con una cuenta de Feria. Cada cobro se paga una sola vez y vence en 24 horas.</p>
</div></template></main>
<dialog x-ref="create" class="feria-operation-dialog" @cancel="if(busy)$event.preventDefault()" aria-label="Crear cobro">
<button data-slot="button" type="button" class="pill" @click="$refs.create.close()" :disabled="busy">Cerrar</button><h2>Crear cobro</h2><p role="alert" class="error" x-show="error" x-text="error"></p>
<form class="business-form" @submit.prevent="createOrder">
<label>Concepto<x-input x-model="draft.concept" minlength="2" maxlength="100" required x-bind:disabled="locked"/></label>
<label>Monto<x-input x-model="draft.amount" inputmode="decimal" required placeholder="0.00" x-bind:disabled="locked"/></label>
<p class="business-network-tag" x-text="network==='base-mainnet'?'Base Mainnet · USDC':'Ethereum Mainnet · USDT'"></p><p class="business-hint">De 0.00001 a 2,000. El enlace conserva el destino de la billetera verificada.</p>
<button data-slot="button" class="business-primary" :disabled="busy" x-text="busy?'Guardando…':locked?'Recuperar el mismo cobro':'Crear cobro'"></button>
</form></dialog>
<dialog x-ref="order" class="feria-operation-dialog" aria-label="Detalle de cobro">
<button data-slot="button" type="button" class="pill" @click="$refs.order.close()" :disabled="busy">Cerrar</button>
<template x-if="selected"><div class="business-order-detail"><div class="business-payment-card"><strong x-text="selected.amount+' '+selected.asset"></strong><h2 x-text="selected.concept"></h2><p x-text="labels[selected.state]"></p></div>
<template x-if="selected.state==='OPEN'"><div><div class="business-link" x-text="link()"></div><button data-slot="button" @click="copy" class="business-primary">Copiar enlace</button><a class="business-text-link" :href="'/pagar/'+selected.id">Abrir cobro</a></div></template>
<dl class="business-receipt"><div><dt>Creado</dt><dd x-text="date(selected.createdAt)"></dd></div><div><dt>Vence</dt><dd x-text="date(selected.expiresAt)"></dd></div></dl>
<p role="alert" class="error" x-show="error" x-text="error"></p><button data-slot="button" class="pill" x-show="selected.state==='OPEN'" @click="cancel" :disabled="busy">Cancelar cobro</button>
</div></template></dialog>
</div></x-layout>

