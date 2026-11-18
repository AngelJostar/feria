<x-layout title="Cobro">
<header class="topbar member-mainnet-topbar"><x-brand section="Cobro"/><a href="{{ route('wallet') }}" class="pill blue">Mi billetera</a></header>
<main class="business-workspace"><section class="business-payment-card"><p>{{ $business }}</p><strong>{{ $order['amount'] }} <span>{{ $order['asset'] }}</span></strong><h1>{{ $order['concept'] }}</h1><span class="business-network-tag">{{ $order['network']==='base-mainnet'?'Base Mainnet':'Ethereum Mainnet' }}</span></section>
@php($labels=['OPEN'=>'Listo para pagar','PENDING'=>'Pago en proceso','PAID'=>'Pagado','FAILED'=>'Pago sin completar','CANCELLED'=>'Cancelado','EXPIRED'=>'Vencido'])
<p class="business-result">{{ $labels[$order['state']] }}</p>
@if($order['state']==='OPEN')
<p class="business-hint">{{ $order['mine'] ? 'Este es un cobro de tu negocio. Compártelo con otra cuenta de Feria.' : 'El procesamiento de pagos todavía no está habilitado en esta versión. Este cobro conserva su referencia y no se ha realizado ningún cargo.' }}</p>
@endif
<dl class="business-receipt"><div><dt>Vence</dt><dd>{{ \Carbon\Carbon::parse($order['expiresAt'])->timezone('America/Mexico_City')->format('d/m/Y H:i') }} · CDMX</dd></div></dl>
</main></x-layout>

