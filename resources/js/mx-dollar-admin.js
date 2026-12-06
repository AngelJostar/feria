import { ADMIN_ADDRESS, validateArtifact } from '../contracts/web/deployment.mjs';
import { validateArtifact as validateMainnetArtifact } from '../contracts/web/mainnet-deployment.mjs';
import { formatMxDollarAmount } from '../contracts/web/issuance-contract.mjs';
import { TreasurySession, treasuryStorageKey } from '../contracts/web/treasury-session.mjs';

const labels = { mint: 'Emitir a tesorería', transfer: 'Distribuir MX$', burn: 'Quemar de tesorería', grant: 'Habilitar emisión', 'grant-pauser': 'Habilitar permiso de pausa', pause: 'Pausar token', unpause: 'Reanudar token' };
const states = { signing: 'Revisa MetaMask', pending: 'Pendiente de confirmación', confirmed: 'Confirmada', failed: 'Fallida', cancelled: 'Cancelada', withdrawn: 'Solicitud retirada sin firma' };
const descriptions = {
    mint: 'Aumenta el suministro y deposita los MX$ de prueba en tesorería.',
    transfer: 'Envía MX$ de tesorería a la dirección indicada. El suministro total se conserva.',
    burn: 'Destruye MX$ de tesorería y reduce el suministro. La quema es irreversible.',
    grant: 'Autoriza a la cuenta administradora para emitir MX$ de prueba.',
    'grant-pauser': 'Autoriza a la cuenta administradora para pausar y reanudar el token.',
    pause: 'Detiene las transferencias, emisiones y quemas para todas las billeteras.',
    unpause: 'Restablece las transferencias, emisiones y quemas del token.',
};

export function displayAmount(value) {
    if (typeof value !== 'string' || !/^\d+(\.\d+)?$/.test(value)) return '—';
    const [whole, fraction] = value.split('.');
    return BigInt(whole).toLocaleString('es-MX') + (fraction ? `.${fraction}` : '');
}

async function request(url, payload, signal) {
    const response = await fetch(url, {
        method: payload === undefined ? 'GET' : 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
        body: payload === undefined ? undefined : JSON.stringify(payload),
        signal: signal ? AbortSignal.any([signal, AbortSignal.timeout(60000)]) : AbortSignal.timeout(60000),
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        const error = new Error(Object.values(data.errors || {}).flat()[0] || data.error || (response.status < 500 ? data.message : null) || 'No se pudo completar la solicitud.');
        error.status = response.status;
        throw error;
    }
    return data;
}

function readRpc(endpoint, label, isMainnet = false) {
    let queue = Promise.resolve();
    let hasRead = false;
    let generation = 0;
    const wait = delay => new Promise(resolve => setTimeout(resolve, delay));
    const read = async (method, params) => {
        if (!['eth_chainId', 'eth_getBalance', 'eth_blockNumber', 'eth_getCode', 'eth_call', 'eth_getTransactionCount',
            'eth_getTransactionByHash', 'eth_getTransactionReceipt', 'eth_getBlockByNumber'].includes(method)) {
            throw new Error('La consulta de red no permite enviar operaciones.');
        }
        const body = JSON.stringify({ jsonrpc: '2.0', id: 1, method, params });
        const delays = isMainnet ? [250, 500] : [];
        let limitedAttempts = 0;
        for (let attempt = 0; ; attempt++) {
            const response = await fetch(endpoint, {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, signal: AbortSignal.timeout(20000), body,
            });
            if (!response.ok) {
                if (isMainnet && response.status === 429 && limitedAttempts < 2) {
                    const retryAfter = response.headers?.get('retry-after');
                    const seconds = typeof retryAfter === 'string' && /^\d+$/.test(retryAfter) ? Number(retryAfter) * 1000 : NaN;
                    const dateDelay = retryAfter ? Date.parse(retryAfter) - Date.now() : NaN;
                    const requestedDelay = Number.isFinite(seconds) ? seconds : dateDelay;
                    const delay = Number.isFinite(requestedDelay) ? Math.max(200, requestedDelay) : [1000, 2000][limitedAttempts];
                    if (delay <= 5000) {
                        limitedAttempts++;
                        await wait(delay);
                        continue;
                    }
                }
                const error = new Error(`No se pudo consultar ${label}.`);
                error.status = response.status;
                error.rpcMethod = method;
                throw error;
            }
            const value = await response.json();
            if (value.error || !Object.hasOwn(value, 'result')) {
                if (value.error?.code === -32001 && /\bblock not found\b/i.test(value.error.message ?? '') && attempt < delays.length) {
                    await wait(delays[attempt]);
                    continue;
                }
                const error = new Error(`${label} no pudo completar la consulta.`);
                error.rpcMethod = method;
                error.rpcCode = Number.isInteger(value.error?.code) ? value.error.code : null;
                throw error;
            }
            return value.result;
        }
    };
    return (method, params = []) => {
        if (!isMainnet) return read(method, params);
        const version = generation;
        const result = queue.then(async () => {
            if (version !== generation) throw new Error(`No se pudo consultar ${label}. Intenta actualizar.`);
            if (hasRead) await wait(200);
            hasRead = true;
            return read(method, params);
        }).catch(error => {
            if (version === generation) generation++;
            throw error;
        });
        queue = result.catch(() => {});
        return result;
    };
}

const dateLabel = value => value ? new Date(value).toLocaleString('es-MX', { timeZone: 'America/Mexico_City' }) : '—';

export function createMxDollarAdministration(config) {
    const chainId = config.chainId ?? 84532;
    if (![8453, 84532].includes(chainId)) throw new Error('La red configurada para MX$ no es compatible.');
    const isMainnet = chainId === 8453;
    const chainHex = `0x${chainId.toString(16)}`;
    const networkLabel = isMainnet ? 'Base Mainnet' : 'Base Sepolia';
    const rpcUrl = isMainnet ? 'https://mainnet.base.org' : 'https://sepolia.base.org';
    if (config.rpcUrl && config.rpcUrl !== rpcUrl) throw new Error('La conexión RPC no corresponde a la red de MX$.');
    const explorerUrl = isMainnet ? 'https://basescan.org' : 'https://sepolia.basescan.org';
    const rpc = readRpc(rpcUrl, networkLabel, isMainnet);
    const contractAddress = config.contractAddress || null;
    const storageKey = contractAddress ? treasuryStorageKey(contractAddress, chainId) : null;
    config = config.routes || config;
    let session, provider, timer, refreshController, destroyed = false, generation = 0;
    const providers = new Map();
    let onWalletChange, onStorage, onVisible, onFocus, onProvider;

    return {
        loading: true, refreshing: false, busy: false, connected: false, configured: !!contractAddress, contractAddress, isMainnet, networkLabel, chainId, explorerUrl, walletLabel: ADMIN_ADDRESS, chainStatus: 'Consultando…',
        metrics: { supply: '—', treasury: '—', distributed: '—', minted: '—', burned: '—', reserves: '—' },
        history: [], customers: [], reserveEntries: [], redemptions: [], syncState: { complete: false, label: 'Historial por consultar' },
        legacy: null,
        historyFilter: 'all',
        historyFilters: [
            { value: 'all', label: 'Todos' }, { value: 'mint', label: 'Emitidos' },
            { value: 'transfer', label: 'Distribuidos' }, { value: 'burn', label: 'Quemados' },
        ],
        operationRecord: null, form: { kind: 'mint', amount: '', recipient: '' },
        recoveryHash: '', reviewInfo: null, unsignedRecovery: null, message: '',

        get canWithdrawUnsignedTransfer() {
            return this.configured && this.operationRecord?.kind === 'transfer' && this.operationRecord.state === 'signing'
                && this.operationRecord.hash === undefined && this.operationRecord.walletHash === undefined;
        },

        get filteredHistory() {
            return this.historyFilter === 'all' ? this.history : this.history.filter(entry => entry.kind === this.historyFilter);
        },
        selectHistoryFilter(value) {
            if (this.historyFilters.some(filter => filter.value === value)) this.historyFilter = value;
        },
        async init() {
            onProvider = event => {
                if (event.detail?.info?.rdns === 'io.metamask' && typeof event.detail.provider?.request === 'function') providers.set(event.detail.info.uuid, event.detail.provider);
            };
            onWalletChange = () => {
                generation++; this.cancelRefresh(); this.connected = false; session?.invalidate(); this.closeReview(); this.closeUnsignedRecovery();
            };
            onStorage = event => {
                if (!storageKey || (event.key !== storageKey && event.key !== null)) return;
                generation++; this.cancelRefresh(); session?.invalidate(); this.closeReview(); this.closeUnsignedRecovery(); this.updateRecord();
            };
            onVisible = () => { generation++; this.cancelRefresh(); if (document.visibilityState !== 'hidden') void this.refresh(true); };
            onFocus = () => void this.refresh(true);
            window.addEventListener('eip6963:announceProvider', onProvider);
            window.addEventListener('storage', onStorage);
            window.addEventListener('focus', onFocus);
            document.addEventListener('visibilitychange', onVisible);
            window.dispatchEvent(new Event('eip6963:requestProvider'));
            try {
                const [data, artifact] = await Promise.all([request(config.show), request(config.artifact)]);
                if (destroyed) return;
                this.applyData(data);
                if (!contractAddress) return;
                session = new TreasurySession({ rpc, wallet: () => provider, artifact: (isMainnet ? validateMainnetArtifact : validateArtifact)(artifact), storage: localStorage, contractAddress, chainId,
                    withLock: action => {
                        if (!navigator.locks) throw new Error('Abre el módulo en localhost o HTTPS para conectar MetaMask.');
                        return navigator.locks.request(storageKey, { ifAvailable: true }, lock => {
                            if (!lock) throw new Error('Hay una operación abierta en otra pestaña.');
                            return action();
                        });
                    },
                });
                this.updateRecord();
            } catch (error) { this.showMessage(error.message); }
            finally { this.loading = false; }
            timer = setInterval(() => void this.refresh(true), 15000);
        },
        destroy() {
            destroyed = true; generation++; this.cancelRefresh(); clearInterval(timer);
            window.removeEventListener('eip6963:announceProvider', onProvider);
            window.removeEventListener('storage', onStorage); window.removeEventListener('focus', onFocus);
            document.removeEventListener('visibilitychange', onVisible);
            for (const name of ['accountsChanged', 'chainChanged', 'disconnect']) provider?.removeListener?.(name, onWalletChange);
        },
        applyData(data) {
            if (data.network && (data.network.chainId !== chainId
                || (data.network.contractAddress || '').toLowerCase() !== (contractAddress || '').toLowerCase())) {
                session?.invalidate(); this.connected = false; this.configured = false; this.closeReview(); this.closeUnsignedRecovery();
                for (const metric of Object.keys(this.metrics)) this.metrics[metric] = '—';
                this.history = []; this.customers = [];
                this.syncState = { complete: false, label: 'Configuración de red modificada' };
                throw new Error('La red o el contrato de MX$ cambió. Recarga la página antes de continuar.');
            }
            this.metrics = {
                supply: displayAmount(data.chain?.supply), treasury: displayAmount(data.chain?.treasuryBalance), distributed: displayAmount(data.chain?.circulating),
                minted: displayAmount(data.indexing?.issued), burned: displayAmount(data.indexing?.burned), reserves: displayAmount(data.reserve?.balance),
            };
            this.chainStatus = !this.configured ? 'Despliegue de MX$ pendiente' : !data.chain?.available ? 'Consulta de red no disponible' : `${data.chain.paused ? 'Token pausado' : 'Token activo'} · bloque confirmado ${data.chain.blockNumber}`;
            this.legacy = data.legacy ? { ...data.legacy, issued: displayAmount(data.legacy.issued), burned: displayAmount(data.legacy.burned), history: (data.legacy.history || []).map(entry => ({ ...entry, amount: displayAmount(entry.amount), typeLabel: ({ mint: 'Emisión', burn: 'Quema', transfer: 'Transferencia' })[entry.type] || entry.type })) } : null;
            this.customers = data.customers || [];
            this.syncState = { complete: !!data.indexing?.complete, label: !this.configured ? 'Disponible después del despliegue' : data.indexing?.complete ? 'Historial confirmado · actualizado' : `Sincronización pendiente${data.indexing?.nextBlock ? ' · bloque ' + data.indexing.nextBlock : ''}` };
            this.history = (data.history || []).map(entry => ({ ...entry, kind: entry.type, type: ({ mint: 'Emisión', burn: 'Quema', transfer: 'Transferencia' })[entry.type] || entry.type, amount: displayAmount(entry.amount), hash: entry.transactionHash, date: entry.timestamp ? dateLabel(entry.timestamp) : `Bloque ${entry.blockNumber}`, actor: '' }));
            this.reserveEntries = (data.reserve?.entries || []).map(entry => ({ ...entry, direction: entry.type === 'deposit' ? 'credit' : 'debit', amount: displayAmount(entry.amount), date: dateLabel(entry.createdAt), actor: entry.actorName || entry.actor?.name || '' }));
            this.redemptions = (data.redemptions || []).map(entry => ({ ...entry, amount: displayAmount(entry.amount), customer: entry.customerName || entry.customer?.name || entry.accountId, date: dateLabel(entry.createdAt) }));
        },
        async refresh(silent = false) {
            if (this.loading || this.refreshing || this.busy || destroyed || (silent && (document.visibilityState === 'hidden' || this.$refs.reviewDialog.open || this.$refs.messageDialog.open || this.$refs.unsignedRecoveryDialog?.open))) return;
            const controller = new AbortController();
            refreshController = controller;
            this.refreshing = true;
            const version = generation;
            try {
                let data = await request(config.show, undefined, controller.signal);
                const index = data.indexing;
                if (config.sync && data.chain?.available && index?.configured && !index.complete
                    && index.nextBlock <= index.confirmedBlock && index.confirmedBlock - index.nextBlock < 1000
                    && version === generation && !destroyed && !controller.signal.aborted) {
                    data = await request(config.sync, {}, controller.signal);
                }
                if (version === generation && !destroyed && !controller.signal.aborted) this.applyData(data);
            }
            catch (error) {
                if (version === generation && !destroyed && !controller.signal.aborted) {
                    this.metrics.supply = this.metrics.treasury = this.metrics.distributed = '—';
                    this.chainStatus = 'Consulta de red no disponible';
                    if (!silent) this.showMessage(error.message);
                }
            } finally {
                if (refreshController === controller) {
                    refreshController = null;
                    this.refreshing = false;
                }
            }
        },
        cancelRefresh() { refreshController?.abort(); refreshController = null; this.refreshing = false; },
        showMessage(message) { this.closeReview(); this.closeUnsignedRecovery(); this.message = message || 'No se pudo completar la operación.'; this.$nextTick(() => { if (!destroyed && !this.$refs.messageDialog.open) this.$refs.messageDialog.showModal(); }); },
        closeMessage() { this.$refs.messageDialog.close(); },
        closeReview() { if (session) session.prepared = null; this.reviewInfo = null; this.$refs.reviewDialog.close(); },
        openUnsignedRecovery() {
            if (this.busy || this.loading || !this.canWithdrawUnsignedTransfer) return;
            this.closeReview();
            this.unsignedRecovery = { id: this.operationRecord.id, recipient: this.operationRecord.recipient,
                amount: `${displayAmount(formatMxDollarAmount(BigInt(this.operationRecord.amount)))} MX$` };
            this.$refs.unsignedRecoveryDialog.showModal();
        },
        closeUnsignedRecovery() { this.unsignedRecovery = null; this.$refs.unsignedRecoveryDialog?.close(); },
        updateRecord() {
            try { const record = session?.record(); this.operationRecord = record ? { ...record, label: `${labels[record.kind]} · ${states[record.state]}` } : null; }
            catch (error) { this.connected = false; this.showMessage(error.message); }
        },
        async run(action) {
            if (this.busy || this.loading) return;
            generation++; this.cancelRefresh(); this.busy = true;
            try { await action(); }
            catch (error) { this.showMessage(error?.code === 4001 ? 'Solicitud cancelada en MetaMask.' : error?.code === -32002 ? 'Revisa la solicitud abierta en MetaMask.' : error.message); }
            finally { this.busy = false; this.updateRecord(); }
        },
        async connectWallet() {
            await this.run(() => this.ensureWalletConnection());
        },
        async ensureWalletConnection() {
            if (!this.configured) throw new Error(`Primero despliega y configura el contrato MX$ en ${networkLabel}.`);
            if (!session) throw new Error('Recarga la página para consultar el contrato.');
            if (!window.isSecureContext || !navigator.locks) throw new Error('Abre el módulo en localhost o HTTPS para conectar MetaMask.');
            this.connected = false; session.invalidate();
            window.dispatchEvent(new Event('eip6963:requestProvider'));
            await new Promise(resolve => setTimeout(resolve, 150));
            if (providers.size > 1) throw new Error('Deja activa una sola extensión MetaMask.');
            const selected = [...providers.values()][0] || (window.ethereum?.isMetaMask && !window.ethereum?.isCoinbaseWallet ? window.ethereum : null);
            if (!selected) throw new Error('Abre esta página en Edge, donde instalaste MetaMask, y pulsa «Conectar y revisar». El navegador integrado no tiene acceso a esa extensión.');
            if (provider !== selected) {
                for (const name of ['accountsChanged', 'chainChanged', 'disconnect']) { provider?.removeListener?.(name, onWalletChange); selected.on?.(name, onWalletChange); }
                provider = selected;
            }
            await provider.request({ method: 'eth_requestAccounts' });
            const chain = await provider.request({ method: 'eth_chainId' });
            if (BigInt(chain) !== BigInt(chainHex)) await provider.request({ method: 'wallet_switchEthereumChain', params: [{ chainId: chainHex }] });
            const revision = session.revision;
            await session.currentTransaction({ kind: 'grant' }); await session.readState(); await session.currentTransaction({ kind: 'grant' });
            if (revision !== session.revision) throw new Error('La conexión cambió. Vuelve a conectar MetaMask.');
            this.connected = true;
        },
        async reviewOperation() {
            await this.run(async () => {
                const form = { ...this.form };
                if (!this.connected) await this.ensureWalletConnection();
                const operation = await session.review(form.kind,
                    ['mint', 'transfer', 'burn'].includes(form.kind) ? form.amount : '',
                    form.kind === 'transfer' ? form.recipient : undefined);
                this.presentReview(operation);
            });
        },
        presentReview(operation) {
            const description = isMainnet ? descriptions[operation.kind].replace('MX$ de prueba', 'MX$') : descriptions[operation.kind];
            this.reviewInfo = { title: labels[operation.kind], description, amount: operation.amount ? `${displayAmount(formatMxDollarAmount(BigInt(operation.amount)))} MX$` : null, recipient: operation.recipient || ADMIN_ADDRESS };
            this.$refs.reviewDialog.showModal();
        },
        async withdrawUnsignedTransfer() {
            const recovery = this.unsignedRecovery;
            await this.run(async () => {
                if (!recovery || !this.canWithdrawUnsignedTransfer) throw new Error('No hay un envío sin firma que recuperar.');
                this.closeUnsignedRecovery();
                if (!this.connected) await this.ensureWalletConnection();
                const record = await session.withdrawUnsignedTransfer({ recordId: recovery.id, confirmedUnsigned: true });
                this.updateRecord();
                this.form = { kind: 'transfer', amount: formatMxDollarAmount(BigInt(record.amount)), recipient: record.recipient };
                const operation = await session.review('transfer', this.form.amount, this.form.recipient);
                this.presentReview(operation);
            });
        },
        async sendOperation() {
            await this.run(async () => {
                if (!this.connected || !session?.prepared) throw new Error('Revisa nuevamente la operación.');
                this.$refs.reviewDialog.close(); this.reviewInfo = null;
                await session.send();
                const record = await session.check(); this.updateRecord();
                this.applyData(await request(config.show));
                this.showMessage(record?.state === 'confirmed' ? `Operación confirmada en ${networkLabel}.` : 'Solicitud enviada. Comprueba su estado antes de crear otra operación.');
            });
        },
        async checkOperation() {
            await this.run(async () => {
                if (!session) throw new Error('Recarga la página para consultar el contrato.');
                const record = await session.check();
                if (['confirmed', 'failed', 'cancelled'].includes(record?.state)) this.applyData(await request(config.show));
                this.showMessage(record ? `${states[record.state]}.` : 'No hay una operación registrada en este navegador.');
            });
        },
        async recoverOperation() {
            await this.run(async () => {
                if (!session) throw new Error('Recarga la página para consultar el contrato.');
                const record = await session.recover(this.recoveryHash.trim());
                this.applyData(await request(config.show)); this.showMessage(`${states[record.state]}.`);
            });
        },
        async syncHistory() { await this.run(async () => { const data = await request(config.sync, {}); this.applyData(data); if (data.syncError) this.showMessage(data.syncError); }); },
    };
}

export function registerMxDollarAdministration(Alpine) {
    Alpine.data('mxDollarAdministration', createMxDollarAdministration);
}
