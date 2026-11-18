<x-layout title="Tesorería de comisiones">
<div class="gas-shell">
    <header class="gas-topbar">
        <x-brand section="Administración" />
        <nav class="gas-topbar-tools" aria-label="Administración de Feria">
            <a class="gas-back" href="{{ route('admin') }}"><svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>Administración</a>
            <a class="gas-back" href="{{ route('admin.reservations') }}">Reservas de envíos</a>
            <a class="gas-back" href="{{ route('admin.costs') }}"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="16" height="20" x="4" y="2" rx="2"/><path d="M9 2v4h6V2"/><path d="M8 11h8M8 16h6"/></svg>Costos operativos</a>
            <form method="post" action="{{ route('access.store') }}">@csrf<input type="hidden" name="action" value="logout"><x-button variant="ghost" type="submit"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>Cerrar sesión</x-button></form>
        </nav>
    </header>

    <main class="gas-main">
        <div class="gas-heading">
            <div><span class="gas-eyebrow">OPERACIÓN DE FERIA</span><h1>Tesorería de comisiones</h1><p>Prepara el ETH de Feria para cubrir comisiones en Ethereum y Base. Cada red tiene su propia billetera, saldo y límites operativos.</p></div>
            <a href="{{ route('admin.gas-treasuries') }}" class="gas-secondary" data-slot="button"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11a8.1 8.1 0 0 0-15.5-2M4 4v5h5"/><path d="M4 13a8.1 8.1 0 0 0 15.5 2M20 20v-5h-5"/></svg>Actualizar registros</a>
        </div>

        @if(session('notice'))<aside class="gas-message gas-message-success" role="status">{{ session('notice') }}</aside>@endif
        @if($errors->any())<aside class="gas-message gas-message-error" role="alert">{{ $errors->first() }}</aside>@endif
        <aside class="gas-message gas-policy-message"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg><div><p><strong>Preparación de tesorería · adelantos automáticos desactivados.</strong></p><p>En esta etapa puedes crear las billeteras de Feria, fondearlas con ETH y guardar límites. Guardar una configuración no envía ETH, compra activos ni cobra USDT o USDC al cliente.</p></div></aside>

        <section class="gas-network-grid">
        @foreach($treasuries as $treasury)
            @php
                $policy = app(\App\Services\GasTreasuries::class)->policy($treasury['row']);
                $ready = (bool) $treasury['wallet'];
                $chainId = $treasury['network'] === 'ETH' ? '1' : '8453';
                $status = $ready ? 'Creada' : ($treasury['started'] ? 'Creación en curso' : 'Por preparar');
                $tone = $ready ? 'success' : ($treasury['started'] ? 'warning' : 'muted');
                $dialogKey = strtolower($treasury['network']);
            @endphp
            <article class="gas-network-card" data-network="{{ $treasury['network'] }}" x-data>
                <header class="gas-network-header"><div class="gas-network-title"><span class="gas-network-icon"><svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 7V6a2 2 0 0 0-2-2H5a3 3 0 0 0 0 6h15v8a2 2 0 0 1-2 2H5a3 3 0 0 1-3-3V7"/><path d="M16 14h.01"/></svg></span><div><h2>{{ $treasury['definition']['label'] }}</h2><p>ETH operativo · red {{ $chainId }}</p></div></div><span class="gas-pill" data-tone="{{ $tone }}">{{ $status }}</span></header>
                <div class="gas-network-body">
                    @if($ready)
                        <div class="gas-balance-line"><div><p class="gas-balance-label">Saldo disponible</p><p class="gas-balance-value">{{ $treasury['wallet']['amount'] ?? 'Sin consultar' }} <span>ETH</span></p><p class="gas-balance-time">Verificada <strong>{{ $treasury['wallet']['verifiedAt'] ?? 'Pendiente' }}</strong></p></div><form method="post" action="{{ route('admin.gas-treasuries.store') }}">@csrf<input type="hidden" name="action" value="balance"><input type="hidden" name="network" value="{{ $treasury['network'] }}"><button type="submit" class="gas-secondary" data-slot="button">Actualizar saldo</button></form></div>
                        <section class="gas-funding"><h3 class="gas-section-heading">Dirección de fondeo</h3><code class="gas-address">{{ $treasury['wallet']['address'] }}</code><p class="gas-funding-caption">Envía solamente ETH por {{ $treasury['definition']['label'] }}.</p></section>
                    @else
                        <div class="gas-setup"><svg aria-hidden="true" width="31" height="31" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 7V6a2 2 0 0 0-2-2H5a3 3 0 0 0 0 6h15v8a2 2 0 0 1-2 2H5a3 3 0 0 1-3-3V7"/><path d="M16 14h.01"/></svg><h3>Prepara la billetera de esta red</h3><p>Una billetera exclusiva de Feria mantendrá el ETH para las comisiones de esta red.</p><button type="button" class="gas-primary" data-slot="button" x-on:click="$refs.setup.showModal()">{{ $treasury['started'] ? 'Reanudar tesorería de '.$treasury['definition']['label'] : 'Crear tesorería de '.($treasury['network'] === 'ETH' ? 'Ethereum' : 'Base') }}</button></div>
                    @endif

                    <section class="gas-card-footer">
                        <div class="gas-policy-heading"><h3>Límites operativos</h3><span class="gas-pill" data-tone="{{ $policy['paused'] ? 'muted' : 'success' }}"><svg aria-hidden="true" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="6" y="4" width="4" height="16"/><rect x="14" y="4" width="4" height="16"/></svg>{{ $policy['paused'] ? 'En pausa' : 'Activa' }}</span></div>
                        <dl class="gas-policy-facts"><div><dt>Reserva mínima</dt><dd>{{ $policy['minReserveEth'] ? $policy['minReserveEth'].' ETH' : 'Sin definir' }}</dd></div><div><dt>Aviso de saldo bajo</dt><dd>{{ $policy['lowBalanceEth'] ? $policy['lowBalanceEth'].' ETH' : 'Sin definir' }}</dd></div><div><dt>Máximo por adelanto</dt><dd>{{ $policy['maxAdvanceEth'] ? $policy['maxAdvanceEth'].' ETH' : 'Sin definir' }}</dd></div><div><dt>Presupuesto diario</dt><dd>{{ $policy['dailyBudgetEth'] ? $policy['dailyBudgetEth'].' ETH' : 'Sin definir' }}</dd></div></dl>
                        <p class="gas-policy-note">La política de esta red está {{ $policy['paused'] ? 'en pausa' : 'activa' }}. Los adelantos automáticos siguen desactivados.</p>
                        <div class="gas-policy-actions"><button type="button" class="gas-secondary" data-slot="button" @disabled(!$ready) x-on:click="$refs.policy.showModal()">Configurar límites y pausa</button></div>
                        @unless($ready)<p class="gas-policy-note gas-policy-create-first">Crea primero la tesorería para guardar sus límites.</p>@endunless
                    </section>
                </div>

                <dialog x-ref="setup" class="gas-dialog" data-slot="dialog-content" x-on:click.self="$el.close()">
                    <div class="gas-dialog-scroll"><button type="button" class="gas-dialog-close" aria-label="Cerrar" x-on:click="$refs.setup.close()">×</button><h2 data-slot="dialog-title">Crear tesorería de {{ $treasury['definition']['label'] }}</h2><p data-slot="dialog-description">La billetera será exclusiva de Feria para cubrir las comisiones de esta red.</p><div class="gas-confirm-content"><p>Esta operación crea una billetera EOA real. No envía fondos y conserva la misma referencia si necesitas reanudarla.</p></div><form method="post" action="{{ route('admin.gas-treasuries.store') }}" class="gas-policy-form">@csrf<input type="hidden" name="action" value="setup"><input type="hidden" name="network" value="{{ $treasury['network'] }}"><input type="hidden" name="confirmedNetwork" value="{{ $treasury['network'] }}"><label class="gas-checkbox"><input type="checkbox" name="confirmRealWallet" value="1" required><span>Confirmo {{ $treasury['definition']['label'] }} y que la billetera usará fondos reales.</span></label><div class="gas-dialog-actions"><button type="button" class="gas-secondary" data-slot="button" x-on:click="$refs.setup.close()">Cancelar</button><button type="submit" class="gas-primary" data-slot="button">{{ $treasury['started'] ? 'Reanudar creación' : 'Crear tesorería' }}</button></div></form></div>
                </dialog>

                @if($ready)
                <dialog x-ref="policy" class="gas-dialog" data-slot="dialog-content" x-on:click.self="$el.close()">
                    <div class="gas-dialog-scroll"><button type="button" class="gas-dialog-close" aria-label="Cerrar" x-on:click="$refs.policy.close()">×</button><h2 data-slot="dialog-title">Límites de {{ $treasury['definition']['label'] }}</h2><p data-slot="dialog-description">Define la política operativa. Los adelantos automáticos permanecen desactivados.</p><form method="post" action="{{ route('admin.gas-treasuries.store') }}" class="gas-policy-form">@csrf<input type="hidden" name="action" value="policy"><input type="hidden" name="network" value="{{ $treasury['network'] }}"><input type="hidden" name="requestId" value="{{ (string) Str::uuid() }}"><input type="hidden" name="version" value="{{ $policy['version'] }}"><input type="hidden" name="paused" value="0"><fieldset>@foreach(['minReserveEth'=>'Reserva mínima · ETH','lowBalanceEth'=>'Aviso de saldo bajo · ETH','maxAdvanceEth'=>'Máximo por adelanto · ETH','dailyBudgetEth'=>'Presupuesto diario · ETH'] as $name=>$label)<label>{{ $label }}<input name="{{ $name }}" value="{{ old($name, $policy[$name]) }}" inputmode="decimal" required placeholder="0.001"></label>@endforeach<label class="gas-checkbox gas-field-wide"><input type="checkbox" name="paused" value="1" @checked(old('paused', $policy['paused']))><span>Mantener esta red en pausa</span></label><label class="gas-field-wide">Motivo y evidencia<textarea name="evidence" required minlength="12" maxlength="2000" rows="3" placeholder="Criterio de límites y referencia de aprobación.">{{ old('evidence') }}</textarea></label></fieldset><div class="gas-dialog-actions"><button type="button" class="gas-secondary" data-slot="button" x-on:click="$refs.policy.close()">Cancelar</button><button type="submit" class="gas-primary" data-slot="button">Guardar límites</button></div></form></div>
                </dialog>
                @endif
            </article>
        @endforeach
        </section>

        @php($auditCount = collect($treasuries)->sum(fn ($treasury) => $treasury['audit']->count()))
        @if($auditCount === 0)
            <section class="gas-empty"><svg aria-hidden="true" width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="16" height="20" x="4" y="2" rx="2"/><path d="M9 2v4h6V2"/><path d="M8 11h8M8 16h6"/></svg><h2>Aún no hay eventos registrados</h2><p>Cuando se creen billeteras o cambien sus límites, el historial aparecerá aquí.</p></section>
        @else
            <div class="gas-audit-heading"><div><h2>Historial de tesorería</h2><p>Cambios recientes de preparación y política.</p></div></div>
            <div class="gas-audit-table-wrap"><table class="gas-audit-table"><thead><tr><th>Fecha</th><th>Red</th><th>Acción</th><th>Versión</th><th>Cuenta</th></tr></thead><tbody>@foreach($treasuries as $treasury)@foreach($treasury['audit'] as $event)<tr><td>{{ $event->created_at }}</td><td><strong>{{ $treasury['definition']['label'] }}</strong></td><td>{{ $event->action }}</td><td>{{ $event->policy_version }}</td><td>{{ $event->actor_account_id }}</td></tr>@endforeach @endforeach</tbody></table></div>
        @endif
    </main>
</div>
</x-layout>
