<x-layout :title="config('mx-dollar.project_symbol').' · Emisión y tesorería'">
    <x-admin-header :section="config('mx-dollar.project_symbol')" />

    <main class="workspace grid gap-6" x-data="mxDollarAdministration(@js($mxDollarConfig))" x-bind:aria-busy="loading || refreshing">
        <header class="flex flex-wrap items-center justify-between gap-4">
            <div class="grid gap-2">
                <span class="text-xs font-semibold tracking-wider text-muted-foreground">{{ strtoupper($mxDollarConfig['networkLabel'] ?? 'Base Sepolia') }} · {{ ($mxDollarConfig['chainId'] ?? 84532) === 8453 ? 'MX$' : 'PROTOTIPO MX$' }}</span>
                <h1 class="text-3xl font-bold tracking-tight">Emisión y tesorería</h1>
                <p class="text-sm text-muted-foreground">Precio variable · Sin respaldo 1 a 1 ni canje garantizado por pesos</p>
            </div>
            <x-button variant="ghost" x-on:click="refresh()" x-bind:disabled="loading || refreshing || busy">
                <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 7v5h-5M4 17v-5h5"/><path d="M6.1 7a7 7 0 0 1 11.6-1L20 9M4 15l2.3 3A7 7 0 0 0 17.9 17"/></svg>
                <span x-text="loading || refreshing ? 'Actualizando…' : 'Actualizar'"></span>
            </x-button>
        </header>

        <nav class="flex flex-wrap gap-3" aria-label="Conexiones de MX$">
            <a href="{{ rtrim($mxDollarConfig['deploymentUrl'], '/').'/wallet.html' }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center justify-center rounded-full bg-secondary px-5 text-sm font-semibold text-secondary-foreground">Conectar Coinbase Wallet ↗</a>
            <a href="{{ rtrim($mxDollarConfig['deploymentUrl'], '/').'/mainnet.html' }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center justify-center rounded-full border border-border bg-card px-5 text-sm font-semibold">{{ ($mxDollarConfig['chainId'] ?? 84532) === 8453 ? 'Ver contrato Mainnet' : 'Preparar piloto Mainnet' }} ↗</a>
        </nav>

        <section class="grid gap-4 md:grid-cols-3" aria-label="Volumen de MX$">
            <article class="grid gap-5 rounded-3xl bg-[#46134d] p-6 text-white">
                <h2 class="text-sm font-medium text-white/80">Suministro total</h2>
                <p class="break-words text-4xl font-semibold tracking-tight tabular-nums" x-text="metrics.supply">—</p>
                <span class="text-xs text-white/70">MX$ existentes</span>
            </article>
            <article class="grid gap-5 rounded-3xl border border-border bg-card p-6">
                <h2 class="text-sm font-medium text-muted-foreground">En tesorería</h2>
                <p class="break-words text-4xl font-semibold tracking-tight tabular-nums" x-text="metrics.treasury">—</p>
                <span class="text-xs text-muted-foreground">MX$ disponibles para distribuir</span>
            </article>
            <article class="grid gap-5 rounded-3xl border border-border bg-card p-6">
                <h2 class="text-sm font-medium text-muted-foreground">Fuera de tesorería</h2>
                <p class="break-words text-4xl font-semibold tracking-tight tabular-nums" x-text="metrics.distributed">—</p>
                <span class="text-xs text-muted-foreground">MX$ en otras billeteras</span>
            </article>
        </section>

        <section class="grid gap-6 rounded-3xl border border-border bg-card p-5 sm:p-6" aria-labelledby="mx-dollar-operations-heading">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="grid gap-1">
                    <h2 id="mx-dollar-operations-heading" class="text-xl font-semibold">Operar MX$</h2>
                    <p class="text-sm text-muted-foreground" x-text="chainStatus"></p>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <span class="max-w-56 break-all font-mono text-xs text-muted-foreground" x-text="walletLabel"></span>
                    <a href="{{ rtrim($mxDollarConfig['deploymentUrl'], '/').(($mxDollarConfig['chainId'] ?? 84532) === 8453 ? '/mainnet.html' : '/') }}" x-cloak x-show="!configured" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center rounded-full bg-secondary px-5 text-sm font-semibold text-secondary-foreground">Crear contrato MX$ ↗</a>
                    <x-button variant="ghost" x-on:click="connectWallet()" x-bind:disabled="busy || loading || !configured">
                        <span x-text="connected ? 'Actualizar conexión' : 'Conectar MetaMask'"></span>
                    </x-button>
                </div>
            </div>

            <form class="grid items-end gap-4 sm:grid-cols-2 xl:grid-cols-4" x-on:submit.prevent="reviewOperation()">
                <label class="grid gap-2 text-sm font-medium" for="mx-dollar-operation">
                    Operación
                    <select id="mx-dollar-operation" x-model="form.kind" x-bind:disabled="busy" class="min-h-11 w-full rounded-xl border border-input bg-background px-3 py-2 focus:outline-2 focus:outline-ring">
                        <optgroup label="Tesorería">
                            <option value="mint">Emitir a tesorería</option>
                            <option value="transfer">Distribuir MX$</option>
                            <option value="burn">Quemar de tesorería</option>
                        </optgroup>
                        <optgroup label="Control del contrato">
                            <option value="grant">Habilitar permiso de emisión</option>
                            <option value="grant-pauser">Habilitar permiso de pausa</option>
                            <option value="pause">Pausar token</option>
                            <option value="unpause">Reanudar token</option>
                        </optgroup>
                    </select>
                </label>
                <label class="grid gap-2 text-sm font-medium" for="mx-dollar-amount" x-show="['mint', 'transfer', 'burn'].includes(form.kind)">
                    Cantidad · MX$
                    <input id="mx-dollar-amount" x-model="form.amount" x-bind:disabled="busy || !['mint', 'transfer', 'burn'].includes(form.kind)" x-bind:required="['mint', 'transfer', 'burn'].includes(form.kind)" inputmode="decimal" autocomplete="off" placeholder="0.00" class="min-h-11 w-full rounded-xl border border-input bg-background px-3 py-2 tabular-nums focus:outline-2 focus:outline-ring">
                </label>
                <label class="grid gap-2 text-sm font-medium" for="mx-dollar-recipient" x-cloak x-show="form.kind === 'transfer'">
                    Dirección de destino
                    <input id="mx-dollar-recipient" x-model="form.recipient" x-bind:disabled="busy || form.kind !== 'transfer'" x-bind:required="form.kind === 'transfer'" list="mx-dollar-customers" autocomplete="off" spellcheck="false" placeholder="0x…" class="min-h-11 w-full rounded-xl border border-input bg-background px-3 py-2 font-mono text-xs focus:outline-2 focus:outline-ring">
                    <datalist id="mx-dollar-customers">
                        <template x-for="customer in customers" x-bind:key="customer.id">
                            <option x-bind:value="customer.address" x-text="customer.name + ' · @' + customer.username"></option>
                        </template>
                    </datalist>
                </label>
                <x-button type="submit" class="min-h-11 rounded-full" x-bind:disabled="busy || loading || !configured">
                    <span x-text="busy ? 'Preparando…' : (connected ? 'Revisar operación' : 'Conectar y revisar')"></span>
                </x-button>
            </form>
            <p class="text-xs text-muted-foreground">{{ ($mxDollarConfig['chainId'] ?? 84532) === 8453 ? 'Base Mainnet · Comisiones en ETH real.' : 'Tokens de prueba, sin valor monetario.' }} Cada operación se confirma en MetaMask. Opera desde una sola pestaña de Feria.</p>

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-border pt-4" x-cloak x-show="operationRecord">
                <div class="grid min-w-0 gap-1">
                    <p class="text-sm font-medium" x-text="operationRecord?.label"></p>
                    <a x-show="/^0x[0-9a-f]{64}$/i.test(operationRecord?.hash || '')" x-bind:href="explorerUrl + '/tx/' + (operationRecord?.hash || '')" target="_blank" rel="noopener noreferrer" class="text-xs underline underline-offset-4">Ver transacción ↗</a>
                </div>
                <div class="flex flex-wrap gap-2">
                    <x-button variant="ghost" x-on:click="checkOperation()" x-bind:disabled="busy || loading || !configured">Comprobar estado</x-button>
                    <x-button class="rounded-full" x-cloak x-show="canWithdrawUnsignedTransfer" x-on:click="openUnsignedRecovery()" x-bind:disabled="busy || loading">Recuperar envío</x-button>
                </div>
            </div>

            <details class="border-t border-border pt-4">
                <summary class="cursor-pointer text-sm text-muted-foreground">Recuperar una operación</summary>
                <form class="mt-4 flex flex-wrap items-end gap-3" x-on:submit.prevent="recoverOperation()">
                    <label class="grid min-w-0 flex-1 gap-2 text-sm" for="mx-dollar-recovery-hash">Hash de transacción
                        <input id="mx-dollar-recovery-hash" x-model="recoveryHash" required pattern="0x[a-fA-F0-9]{64}" spellcheck="false" autocomplete="off" placeholder="0x…" class="min-h-11 w-full rounded-xl border border-input bg-background px-3 py-2 font-mono text-xs focus:outline-2 focus:outline-ring">
                    </label>
                    <x-button variant="ghost" type="submit" class="min-h-11" x-bind:disabled="busy || loading || !configured">Comprobar</x-button>
                </form>
            </details>
        </section>

        <section class="overflow-hidden rounded-3xl border border-border bg-card" aria-labelledby="mx-dollar-history-heading">
            <header class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-4 px-5 pt-5 pb-4 sm:px-6 sm:pt-6 md:grid-cols-[minmax(0,1fr)_minmax(0,22rem)_auto]">
                <div class="grid min-w-0 gap-1">
                    <h2 id="mx-dollar-history-heading" class="text-xl font-semibold">Historial del token</h2>
                    <p class="text-xs text-muted-foreground" x-text="syncState.label"></p>
                </div>
                <dl class="col-span-2 row-start-2 grid min-w-0 grid-cols-2 gap-4 md:col-span-1 md:col-start-2 md:row-start-1 md:gap-6">
                    <div class="grid min-w-0 grid-rows-[1fr_auto] gap-1"><dt class="text-xs text-muted-foreground">Emitidos históricos · MX$</dt><dd class="break-all text-xl font-semibold tabular-nums" x-text="syncState.complete ? metrics.minted : '—'"></dd></div>
                    <div class="grid min-w-0 grid-rows-[1fr_auto] gap-1"><dt class="text-xs text-muted-foreground">Quemados históricos · MX$</dt><dd class="break-all text-xl font-semibold tabular-nums" x-text="syncState.complete ? metrics.burned : '—'"></dd></div>
                </dl>
                <x-button variant="ghost" class="col-start-2 row-start-1 justify-self-end md:col-start-3" x-on:click="syncHistory()" x-bind:disabled="loading || refreshing || busy">Sincronizar</x-button>
            </header>
            <div class="px-5 sm:px-6">
                <div role="group" aria-label="Filtrar historial del token" class="flex gap-1 overflow-x-auto border-b border-[#9d72ad] sm:gap-2">
                    <template x-for="filter in historyFilters" x-bind:key="filter.value">
                        <button type="button" x-on:click="selectHistoryFilter(filter.value)" x-bind:aria-pressed="historyFilter === filter.value" aria-controls="mx-dollar-history-rows" class="min-h-10 flex-1 rounded-t-xl bg-[#eeddf5] px-2 py-2 text-[11px] font-semibold whitespace-nowrap text-[#46134d] transition-colors hover:bg-[#e4c9ee] focus-visible:outline-2 focus-visible:-outline-offset-4 focus-visible:outline-[#46134d] aria-pressed:bg-[#ff9b80] sm:min-w-28 sm:flex-none sm:px-5 sm:text-sm" x-text="filter.label"></button>
                    </template>
                </div>
            </div>
            <div class="overflow-x-auto" x-cloak x-show="history.length">
                <table class="w-full text-left text-sm">
                    <caption class="caption-bottom px-5 py-3 text-left text-xs text-muted-foreground sm:px-6">Últimos 100 movimientos confirmados</caption>
                    <thead class="text-xs text-muted-foreground"><tr><th scope="col" class="px-5 py-4 font-medium sm:px-6">Bloque</th><th scope="col" class="px-4 py-4 font-medium">Operación</th><th scope="col" class="px-4 py-4 text-right font-medium">MX$</th><th scope="col" class="px-4 py-4 font-medium">Origen / destino</th><th scope="col" class="px-5 py-4 font-medium sm:px-6">Transacción</th></tr></thead>
                    <tbody id="mx-dollar-history-rows" class="divide-y divide-border">
                        <template x-for="entry in filteredHistory" x-bind:key="entry.id">
                            <tr>
                                <td class="whitespace-nowrap px-5 py-4 text-xs text-muted-foreground sm:px-6" x-text="entry.date"></td>
                                <td class="px-4 py-4"><p class="font-medium" x-text="entry.type"></p><p class="text-xs text-muted-foreground" x-text="entry.actor"></p></td>
                                <td class="whitespace-nowrap px-4 py-4 text-right font-medium tabular-nums" x-text="entry.amount"></td>
                                <td class="max-w-56 px-4 py-4 font-mono text-xs text-muted-foreground"><p class="truncate" x-bind:title="entry.from" x-text="entry.from || '—'"></p><p class="truncate" x-bind:title="entry.to" x-text="entry.to || '—'"></p></td>
                                <td class="px-5 py-4 sm:px-6"><a x-show="/^0x[0-9a-f]{64}$/i.test(entry.hash || '')" x-bind:href="explorerUrl + '/tx/' + entry.hash" target="_blank" rel="noopener noreferrer" class="whitespace-nowrap text-xs underline underline-offset-4">Ver detalle ↗</a></td>
                            </tr>
                        </template>
                        <tr x-show="!filteredHistory.length">
                            <td colspan="5" class="px-5 py-6 text-sm text-muted-foreground sm:px-6" role="status">Sin movimientos en este filtro.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="p-6 text-sm text-muted-foreground" x-show="!history.length" x-text="loading || refreshing ? 'Consultando movimientos…' : 'Sin movimientos sincronizados.'"></p>
        </section>

        <details class="group/legacy overflow-hidden rounded-3xl border border-border bg-card" x-cloak x-show="legacy">
            <summary class="flex cursor-pointer list-none items-center justify-between gap-4 p-5 font-semibold sm:p-6 [&::-webkit-details-marker]:hidden">
                Historial anterior · MXNT
                <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="transition-transform group-open/legacy:rotate-180"><path d="m6 9 6 6 6-6"/></svg>
            </summary>
            <div class="grid gap-4 border-t border-border p-5 sm:p-6">
                <p class="text-xs text-muted-foreground">Archivo del contrato anterior. Estos movimientos no forman parte del saldo de MX$.</p>
                <a x-bind:href="legacy ? 'https://sepolia.basescan.org/token/' + legacy.contractAddress : '#'" target="_blank" rel="noopener noreferrer" class="w-fit text-sm underline underline-offset-4">Consultar MXNT en Base Sepolia ↗</a>
                <dl class="grid grid-cols-2 gap-4 text-sm">
                    <div><dt class="text-muted-foreground">Emitidos · MXNT</dt><dd class="mt-1 font-semibold tabular-nums" x-text="legacy?.issued"></dd></div>
                    <div><dt class="text-muted-foreground">Quemados · MXNT</dt><dd class="mt-1 font-semibold tabular-nums" x-text="legacy?.burned"></dd></div>
                </dl>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <caption class="caption-bottom pt-3 text-left text-xs text-muted-foreground">Últimos movimientos archivados · Solo consulta</caption>
                        <thead class="text-xs text-muted-foreground"><tr><th scope="col" class="py-3 pr-4 font-medium">Bloque</th><th scope="col" class="px-4 py-3 font-medium">Operación</th><th scope="col" class="px-4 py-3 text-right font-medium">MXNT</th><th scope="col" class="py-3 pl-4 font-medium">Transacción</th></tr></thead>
                        <tbody class="divide-y divide-border">
                            <template x-for="entry in (legacy?.history || [])" x-bind:key="entry.id">
                                <tr><td class="py-3 pr-4 tabular-nums" x-text="entry.blockNumber"></td><td class="px-4 py-3" x-text="entry.typeLabel"></td><td class="px-4 py-3 text-right tabular-nums" x-text="entry.amount"></td><td class="py-3 pl-4"><a x-bind:href="'https://sepolia.basescan.org/tx/' + entry.transactionHash" target="_blank" rel="noopener noreferrer" class="whitespace-nowrap text-xs underline underline-offset-4">Ver detalle ↗</a></td></tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>
        </details>

        <section class="grid gap-4" aria-label="Registros de tesorería">
            <details class="group/reserves overflow-hidden rounded-3xl border border-border bg-card">
                <summary class="flex cursor-pointer list-none items-center justify-between gap-4 p-5 font-semibold sm:p-6 [&::-webkit-details-marker]:hidden">
                    Archivo de reservas simuladas
                    <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="transition-transform group-open/reserves:rotate-180"><path d="m6 9 6 6 6-6"/></svg>
                </summary>
                <div class="grid gap-5 border-t border-border p-5 sm:p-6">
                    <div class="flex flex-wrap items-end justify-between gap-3">
                        <div class="grid gap-1"><span class="text-xs text-muted-foreground">Saldo registrado · MXN de prueba</span><strong class="text-3xl font-semibold tabular-nums" x-text="metrics.reserves">—</strong></div>
                        <p class="text-xs text-muted-foreground">Solo consulta · Estos registros no respaldan MX$</p>
                    </div>
                    <div class="overflow-x-auto" x-show="reserveEntries.length">
                        <table class="w-full text-left text-sm">
                            <caption class="sr-only">Registro de reservas simuladas</caption>
                            <thead class="text-xs text-muted-foreground"><tr><th scope="col" class="py-3 pr-4 font-medium">Fecha</th><th scope="col" class="px-4 py-3 font-medium">Movimiento</th><th scope="col" class="px-4 py-3 text-right font-medium">MXN</th><th scope="col" class="px-4 py-3 font-medium">Referencia</th><th scope="col" class="py-3 pl-4 font-medium">Registrado por</th></tr></thead>
                            <tbody class="divide-y divide-border"><template x-for="entry in reserveEntries" x-bind:key="entry.id"><tr><td class="whitespace-nowrap py-3 pr-4 text-xs text-muted-foreground" x-text="entry.date"></td><td class="px-4 py-3" x-text="entry.direction === 'credit' ? 'Ingreso' : 'Retiro'"></td><td class="px-4 py-3 text-right tabular-nums" x-text="entry.amount"></td><td class="max-w-64 break-words px-4 py-3" x-text="entry.reference"></td><td class="py-3 pl-4 text-xs text-muted-foreground" x-text="entry.actor"></td></tr></template></tbody>
                        </table>
                    </div>
                    <p class="text-sm text-muted-foreground" x-show="!reserveEntries.length">Sin registros.</p>
                </div>
            </details>

            <details class="group/redemptions overflow-hidden rounded-3xl border border-border bg-card">
                <summary class="flex cursor-pointer list-none items-center justify-between gap-4 p-5 font-semibold sm:p-6 [&::-webkit-details-marker]:hidden">
                    Archivo de canjes simulados
                    <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="transition-transform group-open/redemptions:rotate-180"><path d="m6 9 6 6 6-6"/></svg>
                </summary>
                <div class="grid gap-5 border-t border-border p-5 sm:p-6">
                    <p class="text-xs text-muted-foreground">Solo consulta · No representan pagos ni un derecho de canje</p>
                    <div class="overflow-x-auto" x-show="redemptions.length">
                        <table class="w-full text-left text-sm">
                            <caption class="sr-only">Solicitudes de canje de prueba</caption>
                            <thead class="text-xs text-muted-foreground"><tr><th scope="col" class="py-3 pr-4 font-medium">Cliente</th><th scope="col" class="px-4 py-3 text-right font-medium">MX$</th><th scope="col" class="px-4 py-3 font-medium">Referencia</th><th scope="col" class="py-3 pl-4 font-medium">Estado histórico</th></tr></thead>
                            <tbody class="divide-y divide-border"><template x-for="entry in redemptions" x-bind:key="entry.id"><tr><td class="py-3 pr-4"><p x-text="entry.customer"></p><p class="whitespace-nowrap text-xs text-muted-foreground" x-text="entry.date"></p></td><td class="px-4 py-3 text-right tabular-nums" x-text="entry.amount"></td><td class="max-w-64 break-words px-4 py-3" x-text="entry.reference"></td><td class="py-3 pl-4 text-xs" x-text="entry.status === 'requested' ? 'Solicitado' : (entry.status === 'cancelled' ? 'Cancelado' : entry.status)"></td></tr></template></tbody>
                        </table>
                    </div>
                    <p class="text-sm text-muted-foreground" x-show="!redemptions.length">Sin solicitudes.</p>
                </div>
            </details>
        </section>

        <dialog x-ref="unsignedRecoveryDialog" class="m-auto max-h-[90dvh] w-[calc(100%-2rem)] max-w-lg overflow-y-auto rounded-3xl border border-border bg-background p-6 text-foreground backdrop:bg-black/40 sm:p-8" aria-labelledby="mx-dollar-unsigned-title" aria-describedby="mx-dollar-unsigned-description" x-on:cancel.prevent="closeUnsignedRecovery()">
            <div class="grid gap-5">
                <h2 id="mx-dollar-unsigned-title" class="text-xl font-semibold">Recuperar envío sin firma</h2>
                <p id="mx-dollar-unsigned-description" class="text-sm text-muted-foreground">Continúa solo si nunca confirmaste este envío y ya no hay una solicitud abierta en MetaMask. Si firmaste o no lo recuerdas, usa «Comprobar estado» o recupera la transacción con su hash.</p>
                <dl class="grid gap-3 rounded-2xl border border-border bg-card p-4 text-sm">
                    <div class="grid gap-1"><dt class="text-xs text-muted-foreground">Red</dt><dd>{{ $mxDollarConfig['networkLabel'] ?? 'Base Sepolia' }} · {{ $mxDollarConfig['chainId'] ?? 84532 }}</dd></div>
                    <div class="grid gap-1"><dt class="text-xs text-muted-foreground">Cantidad</dt><dd class="text-lg font-semibold tabular-nums" x-text="unsignedRecovery?.amount"></dd></div>
                    <div class="grid gap-1"><dt class="text-xs text-muted-foreground">Destino</dt><dd class="break-all font-mono text-xs" x-text="unsignedRecovery?.recipient"></dd></div>
                </dl>
                <p class="text-xs text-muted-foreground">Conservaremos la solicitud anterior y volverás a revisar el envío. Esto no mueve fondos ni cancela una transacción en la red.</p>
                <div class="flex flex-wrap justify-end gap-3">
                    <x-button variant="ghost" x-on:click="closeUnsignedRecovery()" x-bind:disabled="busy">Volver</x-button>
                    <x-button class="rounded-full" x-on:click="withdrawUnsignedTransfer()" x-bind:disabled="busy || !unsignedRecovery">No firmé · Recuperar</x-button>
                </div>
            </div>
        </dialog>

        <dialog x-ref="reviewDialog" class="m-auto max-h-[90dvh] w-[calc(100%-2rem)] max-w-lg overflow-y-auto rounded-3xl border border-border bg-background p-6 text-foreground backdrop:bg-black/40 sm:p-8" aria-labelledby="mx-dollar-review-title" aria-describedby="mx-dollar-review-description" x-on:cancel.prevent="closeReview()">
            <div class="grid gap-6">
                <h2 id="mx-dollar-review-title" class="text-xl font-semibold" x-text="reviewInfo?.title || 'Revisar operación'"></h2>
                <p id="mx-dollar-review-description" class="text-sm text-muted-foreground" x-text="reviewInfo?.description"></p>
                <dl class="grid gap-4 rounded-2xl border border-border bg-card p-4 text-sm">
                    <div class="grid gap-1"><dt class="text-xs text-muted-foreground">Red</dt><dd>{{ $mxDollarConfig['networkLabel'] ?? 'Base Sepolia' }} · {{ $mxDollarConfig['chainId'] ?? 84532 }}</dd></div>
                    <div class="grid gap-1"><dt class="text-xs text-muted-foreground">Contrato MX$</dt><dd class="break-all font-mono text-xs">{{ $mxDollarConfig['contractAddress'] ?? 'Pendiente de despliegue' }}</dd></div>
                    <div class="grid gap-1" x-show="reviewInfo?.amount"><dt class="text-xs text-muted-foreground">Cantidad</dt><dd class="text-lg font-semibold tabular-nums" x-text="reviewInfo?.amount"></dd></div>
                    <div class="grid gap-1" x-show="reviewInfo?.recipient"><dt class="text-xs text-muted-foreground">Dirección</dt><dd class="break-all font-mono text-xs" x-text="reviewInfo?.recipient"></dd></div>
                </dl>
                <p class="text-xs text-muted-foreground">MetaMask mostrará la comisión en {{ ($mxDollarConfig['chainId'] ?? 84532) === 8453 ? 'ETH real' : 'ETH de prueba' }}.</p>
                <div class="flex flex-wrap justify-end gap-3">
                    <x-button variant="ghost" x-on:click="closeReview()" x-bind:disabled="busy">Cancelar</x-button>
                    <x-button class="rounded-full" x-on:click="sendOperation()" x-bind:disabled="busy || !connected"><span x-text="busy ? 'Esperando MetaMask…' : 'Continuar en MetaMask'"></span></x-button>
                </div>
            </div>
        </dialog>

        <dialog x-ref="messageDialog" class="m-auto max-h-[90dvh] w-[calc(100%-2rem)] max-w-md overflow-y-auto rounded-3xl border border-border bg-background p-6 text-foreground backdrop:bg-black/40 sm:p-8" aria-labelledby="mx-dollar-message-title" aria-describedby="mx-dollar-message-content" x-on:cancel.prevent="closeMessage()">
            <div class="grid gap-5">
                <h2 id="mx-dollar-message-title" class="text-xl font-semibold">Aviso</h2>
                <p id="mx-dollar-message-content" class="break-words text-sm" x-text="message"></p>
                <x-button variant="ghost" class="w-full rounded-full bg-secondary" x-on:click="closeMessage()">Cerrar</x-button>
            </div>
        </dialog>
    </main>
</x-layout>
