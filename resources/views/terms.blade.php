<x-layout title="Condiciones de billetera y comisiones">
<main style="max-width:760px;margin:0 auto;padding:32px 24px 64px;line-height:1.7">
    <x-brand section="Condiciones" />
    <h1 style="font-size:clamp(1.7rem,4vw,2.3rem);font-weight:700;line-height:1.2;margin:32px 0 12px">{{ config('feria.policy.title') }}</h1>
    <p style="color:#6a6675">Versión {{ config('feria.policy.version') }} · {{ config('feria.policy.date') }}</p>
    <p style="padding:18px;margin:24px 0;background:#eee8fa;border-radius:16px">Al enviar, debe quedar 1 USDT en Ethereum o 1 USDC en Base. Esa unidad sigue siendo tuya. Hoy la comisión de red se paga con tu ETH; los adelantos y cobros automáticos de Feria siguen desactivados.</p>
    @foreach(config('feria.policy.sections') as $section)
    <section style="margin-top:28px"><h2 style="font-size:1.15rem;font-weight:700;margin-bottom:8px">{{ $loop->iteration }}. {{ $section['title'] }}</h2><p>{{ $section['text'] }}</p></section>
    @endforeach
    <nav aria-label="Volver a Feria" style="display:flex;gap:24px;flex-wrap:wrap;margin-top:36px"><a href="{{ route('wallet') }}" style="text-decoration:underline">Ir a mi billetera</a><a href="{{ route('login', ['mode' => 'register']) }}" style="text-decoration:underline">Ir al registro</a></nav>
</main>
</x-layout>
