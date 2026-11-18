<x-layout title="Costos operativos">
<div class="costs-shell" x-data="feriaCosts">
<header class="costs-topbar"><x-brand section="Administración"/><nav class="costs-topbar-tools" aria-label="Administración de Feria"><a class="costs-back" href="{{ route('admin') }}"><svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>Administración</a><a class="costs-back" href="{{ route('admin.reservations') }}">Reservas de envíos</a><a class="costs-back" href="{{ route('admin.gas-treasuries') }}">Tesorería de comisiones</a><form method="post" action="{{ route('access.store') }}">@csrf<input type="hidden" name="action" value="logout"><x-button variant="ghost" type="submit"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>Cerrar sesión</x-button></form></nav></header>
<main class="costs-main">
<div class="costs-heading"><div><span class="costs-eyebrow">OPERACIÓN DE FERIA</span><h1>Costos operativos</h1><p>Desglose de la creación de billeteras y la recepción inicial de fondos. Identifica cuánto absorbe Feria y conserva la evidencia de cada costo.</p></div><div class="costs-heading-actions"><button data-slot="button" class="costs-secondary" @click="exportCsv" :disabled="busy || !data?.total"><svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></svg>Exportar CSV</button><button data-slot="button" class="costs-primary" @click="sync" :disabled="busy"><svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/></svg><span x-text="busy ? 'Actualizando…' : 'Actualizar'">Actualizar</span></button></div></div>
<aside class="costs-message costs-policy"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg><div><p><strong>Feria asume sus costos de creación y recepción inicial.</strong> El gas del remitente no se incluye como gasto de Feria; un reembolso requiere evidencia.</p><p>Actualizar incorpora billeteras y movimientos ya verificados por Feria. Esta tabla no ejecuta pagos, compras de ETH ni cobros al cliente.</p></div></aside>
<p class="costs-message costs-message-error" role="alert" x-show="error" x-text="error" x-cloak></p><p class="costs-message costs-message-success" role="status" x-show="notice" x-text="notice" x-cloak></p>
<template x-if="data"><section class="costs-summary" aria-label="Resumen de los filtros aplicados">
<div class="costs-summary-card costs-summary-total"><span>Absorbido por Feria · confirmado</span><template x-for="total in data.summary.confirmedByCurrency" :key="total.currency"><strong x-text="total.amount+' '+total.currency"></strong></template><p class="costs-summary-empty" x-show="!data.summary.confirmedByCurrency.length">Sin costos confirmados</p><small>Cada moneda se totaliza por separado.</small></div>
<div class="costs-summary-card"><span>Equivalente documentado en USD</span><strong x-text="data.summary.confirmedUsd+' USD'"></strong><small x-text="data.summary.confirmedWithoutUsd ? data.summary.confirmedWithoutUsd+' costos confirmados sin conversión documentada, excluidos de este total.' : 'Solo incluye importes USD o conversiones con fuente y fecha.'"></small></div>
<div class="costs-summary-card costs-pending-card"><span>Por conciliar</span><strong x-text="data.summary.pendingCount"></strong><small>Importes pendientes de evidencia; no equivalen a cero.</small></div>
<div class="costs-summary-card"><span>Sin cargo</span><strong x-text="data.summary.notChargedCount"></strong><small>Registros conciliados sin costo.</small></div>
</section></template>
<form class="costs-filters" @submit.prevent="apply">
<label class="costs-search">Usuario o referencia<svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg><input x-model="filters.q" maxlength="120" placeholder="Nombre, alias, wallet o hash"></label>
<label>Desde · CDMX<input type="date" x-model="filters.from" :max="filters.to"></label><label>Hasta · CDMX<input type="date" x-model="filters.to" :min="filters.from"></label>
<label>Red<select x-model="filters.network"><option value="">Todas las redes</option><option value="ETH">Ethereum Mainnet</option><option value="BASE">Base Mainnet</option></select></label>
<label>Concepto<select x-model="filters.stage"><option value="">Todos los conceptos</option><option value="WALLET_CREATION">Creación de billetera</option><option value="INITIAL_RECEIPT">Recepción inicial</option></select></label>
<label>Estado<select x-model="filters.status"><option value="">Todos los estados</option><option value="PENDING">Por conciliar</option><option value="CONFIRMED">Confirmado</option><option value="NOT_CHARGED">Sin cargo</option></select></label>
<label>A cargo de<select x-model="filters.payer"><option value="">Todos</option><option value="FERIA">Feria</option><option value="EXTERNAL">Emisor externo</option></select></label>
<div class="costs-filter-actions"><p>Fechas del evento y horarios de Ciudad de México. El resumen y el CSV usan todos los resultados filtrados.</p><div><button data-slot="button" type="button" class="costs-secondary" @click="clear" :disabled="busy">Limpiar</button><button data-slot="button" type="submit" class="costs-secondary" :disabled="busy"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>Aplicar filtros</button></div></div>
</form>
<div class="costs-list-heading"><h2>Detalle por operación <span x-text="data ? '· '+data.total : ''"></span></h2><p role="status" x-show="busy">Consultando registros…</p></div>
<template x-if="data && !data.rows.length"><section class="costs-empty"><h2 x-text="Object.values(applied).some(Boolean) ? 'Sin coincidencias' : 'Aún no hay costos registrados'"></h2><p>Selecciona Actualizar para recopilar la creación de billeteras y las recepciones iniciales disponibles. Los cargos del proveedor se confirmarán con factura, estado de cuenta u otra evidencia; un importe desconocido aparecerá por conciliar.</p></section></template>
<template x-if="data && data.rows.length"><div>
<div class="costs-table-wrap" tabindex="0" role="region" aria-label="Tabla de costos operativos, desplazable horizontalmente"><table class="costs-table"><thead><tr><th>Fecha del evento · CDMX</th><th>Usuario</th><th>Red / activo</th><th>Concepto</th><th>Referencia de operación</th><th>Monto recibido</th><th>A cargo de</th><th>Estado</th><th>Costo exacto</th><th>Equivalente USD</th><th>Detalle</th></tr></thead>
<tbody><template x-for="row in data.rows" :key="row.id"><tr>
<td x-text="date(row.eventAt)"></td><td><strong x-text="row.userName"></strong><small x-text="'@'+row.userHandle"></small></td>
<td><strong x-text="labels[row.network]"></strong><small x-text="row.asset"></small></td><td><strong x-text="labels[row.stage]"></strong><small x-text="row.concept"></small></td>
<td><code class="costs-hash" x-text="row.txHash || row.providerReference || row.walletId"></code></td><td x-text="row.receivedAmount===null ? 'No aplica' : row.receivedAmount+' '+row.asset"></td>
<td x-text="labels[row.payer]"></td><td><span class="costs-pill" :data-status="row.feeStatus" x-text="labels[row.feeStatus]"></span></td>
<td x-text="row.feeStatus==='PENDING' ? 'Por conciliar' : row.feeStatus==='NOT_CHARGED' ? 'Sin cargo' : row.costAmount+' '+row.costCurrency"></td><td x-text="row.usdAmount===null ? 'Sin conversión' : row.usdAmount+' USD'"></td>
<td><button data-slot="button" class="costs-secondary" @click="open(row.id)">Ver detalle</button></td>
</tr></template></tbody></table></div>
<div class="costs-pagination"><span x-text="'Página '+page+' de '+Math.max(1,Math.ceil(data.total/50))"></span><div><button data-slot="button" class="costs-secondary" @click="page--; refresh()" :disabled="busy || page<=1">Anterior</button><button data-slot="button" class="costs-secondary" @click="page++; refresh()" :disabled="busy || page*50>=data.total">Siguiente</button></div></div>
</div></template>
<p class="costs-footer" x-text="data?.notice"></p>
</main>
<dialog x-ref="detail" class="feria-operation-dialog" @cancel="if(saving) $event.preventDefault()" aria-labelledby="cost-detail-heading">
<div class="costs-heading"><h2 id="cost-detail-heading">Detalle y conciliación</h2><button data-slot="button" class="costs-secondary" @click="$refs.detail.close()" :disabled="saving" aria-label="Cerrar detalle">Cerrar</button></div>
<p role="alert" class="costs-message costs-message-error" x-show="detailError" x-text="detailError"></p>
<template x-if="detail"><div>
<dl class="costs-detail-grid"><div><dt>Usuario</dt><dd x-text="detail.row.userName"></dd></div><div><dt>Concepto</dt><dd x-text="detail.row.concept"></dd></div><div><dt>Billetera</dt><dd class="costs-code" x-text="detail.row.walletAddress"></dd></div><div><dt>Transacción / referencia</dt><dd class="costs-code" x-text="detail.row.txHash || detail.row.providerReference"></dd></div></dl>
<form class="feria-reconcile-form" @submit.prevent="reconcile" @input="form.requestId=crypto.randomUUID()">
<h3>Conciliar con evidencia</h3>
<div class="costs-detail-grid">
<label>A cargo de<select x-model="form.payer" required><option value="FERIA">Feria</option><option value="EXTERNAL">Emisor externo</option></select></label>
<label>Estado<select x-model="form.status" @change="if(form.status==='PENDING') form.amount=''; if(form.status==='NOT_CHARGED') form.amount='0'" required><option value="PENDING">Por conciliar</option><option value="CONFIRMED">Confirmado</option><option value="NOT_CHARGED">Sin cargo</option></select></label>
<label>Moneda<input x-model="form.currency" maxlength="12" placeholder="USD / ETH" :required="form.status!=='PENDING'"></label>
<label>Importe exacto<input x-model="form.amount" inputmode="decimal" :disabled="form.status==='PENDING'" :required="form.status!=='PENDING'" placeholder="0.00"></label>
<label>Tipo de cambio a USD<input x-model="form.fxRate" inputmode="decimal" placeholder="Opcional"></label><label>Fuente del tipo de cambio<input x-model="form.fxSource" maxlength="300"></label><label>Fecha del tipo de cambio · UTC<input type="datetime-local" x-model="form.fxAt"></label>
</div>
<label>Referencia y explicación del comprobante<textarea x-model="form.evidence" minlength="12" maxlength="3000" required rows="4"></textarea></label>
<button data-slot="button" type="submit" class="costs-primary" :disabled="saving" x-text="saving ? 'Guardando…' : 'Guardar conciliación'"></button>
</form>
<h3>Historial de cambios</h3><template x-for="audit in detail.audit" :key="audit.requestId"><article class="feria-cost-audit"><strong x-text="'Versión '+audit.version+' · '+(audit.action==='DISCOVER'?'Registro inicial':'Conciliación')"></strong><p x-text="date(audit.createdAt)"></p><p x-text="audit.after.evidence"></p></article></template>
</div></template>
</dialog>
</div>
</x-layout>

