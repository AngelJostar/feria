import { PILOT_LOCK_KEY, PILOT_STORAGE_KEY, validateMainnetArtifact, validateMainnetConfig } from './mainnet-deployment.mjs';
import { MainnetPilotSession } from './mainnet-pilot-session.mjs';

const operationLabels = { deploy: 'Crear contrato MX$', grant: 'Habilitar emisión', mint: 'Emitir 1,000 MX$ a tesorería' };
const descriptions = {
    deploy: 'Publica un contrato nuevo con suministro de 0 MX$. La emisión se autoriza por separado.',
    grant: 'Autoriza a la cuenta administradora a emitir MX$. Este paso no crea tokens.',
    mint: 'Crea los 1,000 MX$ iniciales y los deposita en la tesorería indicada.',
};
const recordStates = { signing: 'Revisa MetaMask', pending: 'Pendiente de confirmación', confirmed: 'Operación confirmada', failed: 'Operación no realizada', cancelled: 'Solicitud cancelada' };
const readMethods = new Set(['eth_chainId', 'eth_getBalance', 'eth_blockNumber', 'eth_getCode', 'eth_call', 'eth_getTransactionCount',
    'eth_getTransactionByHash', 'eth_getTransactionReceipt', 'eth_getBlockByNumber', 'eth_getLogs', 'eth_estimateGas', 'eth_gasPrice', 'eth_maxPriorityFeePerGas']);

export function createMainnetReadRpc({ fetch: fetcher = globalThis.fetch,
    wait = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds)),
    warn = (message, details) => console.warn(message, details),
} = {}) {
    const primaryEndpoint = 'https://mainnet.base.org';
    const historyEndpoint = 'https://base-rpc.publicnode.com';
    const quantityPattern = /^0x[0-9a-f]{1,64}(?![\s\S])/i;
    const hashPattern = /^0x[0-9a-f]{64}(?![\s\S])/i;

    async function request(endpoint, method, params = [], signal) {
        const body = JSON.stringify({ jsonrpc: '2.0', id: 1, method, params });
        const delays = [250, 500];
        for (let attempt = 0; ; attempt++) {
            signal?.throwIfAborted();
            const timeout = AbortSignal.timeout(20000);
            const response = await fetcher(endpoint, {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, body,
                signal: signal ? AbortSignal.any([signal, timeout]) : timeout,
            });
            signal?.throwIfAborted();
            if (!response.ok) {
                warn('MX$ Mainnet: lectura HTTP rechazada', { method, status: response.status });
                throw new Error('No se pudo consultar Base Mainnet. Intenta actualizar.');
            }
            const data = await response.json();
            signal?.throwIfAborted();
            if (data?.error) {
                const code = typeof data.error.code === 'number' ? data.error.code : null;
                const message = typeof data.error.message === 'string' ? data.error.message : '';
                warn('MX$ Mainnet: lectura RPC rechazada', {
                    method, code, message: message.replace(/0x[0-9a-f]{40,}/gi, '[hex omitido]').replace(/[\r\n\t]+/g, ' ').slice(0, 160),
                });
                if (code === -32001 && /\bblock not found\b/i.test(message) && attempt < delays.length) {
                    await wait(delays[attempt]);
                    continue;
                }
            }
            if (!data || data.error || !Object.hasOwn(data, 'result')) throw new Error('Base Mainnet devolvió una respuesta incompleta.');
            return data.result;
        }
    }

    return async function rpc(method, params = [], { signal } = {}) {
        if (!readMethods.has(method)) throw new Error('La conexión pública solo admite consultas de Base Mainnet.');
        signal?.throwIfAborted();
        if (method !== 'eth_getLogs') return request(primaryEndpoint, method, params, signal);

        const filter = params?.[0];
        if (!Array.isArray(params) || params.length !== 1 || !filter || typeof filter !== 'object' || Array.isArray(filter)
            || typeof filter.fromBlock !== 'string' || !quantityPattern.test(filter.fromBlock)
            || typeof filter.toBlock !== 'string' || !quantityPattern.test(filter.toBlock)
            || BigInt(filter.fromBlock) > BigInt(filter.toBlock) || Object.hasOwn(filter, 'blockHash')) {
            throw new Error('El historial requiere un rango de bloques explícito de Base Mainnet.');
        }
        const historyParams = JSON.parse(JSON.stringify(params));
        const endBlock = historyParams[0].toBlock;
        const historyChain = await request(historyEndpoint, 'eth_chainId', [], signal);
        if (typeof historyChain !== 'string' || !quantityPattern.test(historyChain) || BigInt(historyChain) !== 8453n) {
            throw new Error('La consulta del historial no corresponde a Base Mainnet (8453).');
        }
        const logs = await request(historyEndpoint, method, historyParams, signal);
        if (!Array.isArray(logs)) throw new Error('No se pudo comprobar el historial de emisión Mainnet.');
        const blocks = await Promise.all([
            request(primaryEndpoint, 'eth_getBlockByNumber', [endBlock, false], signal),
            request(historyEndpoint, 'eth_getBlockByNumber', [endBlock, false], signal),
        ]);
        const validBlock = block => block && typeof block.number === 'string' && quantityPattern.test(block.number)
            && BigInt(block.number) === BigInt(endBlock) && typeof block.hash === 'string' && hashPattern.test(block.hash)
            && !/^0x0{64}$/i.test(block.hash);
        if (!blocks.every(validBlock) || blocks[0].hash.toLowerCase() !== blocks[1].hash.toLowerCase()) {
            throw new Error('No se pudo confirmar el bloque del historial de Base Mainnet. Intenta actualizar.');
        }
        return logs;
    };
}

export function createMainnetPage({
    document: pageDocument = globalThis.document,
    window: pageWindow = globalThis.window,
    navigator: pageNavigator = globalThis.navigator,
    storage = globalThis.localStorage,
    fetch: fetcher = globalThis.fetch,
    Session = MainnetPilotSession,
    readTimeoutMs = 60000,
} = {}) {
    const ui = Object.fromEntries([...pageDocument.querySelectorAll('[id]')].map(element => [element.id, element]));
    const providers = new Map();
    const listeners = [];
    const rpc = createMainnetReadRpc({ fetch: fetcher });
    let session, config, provider, state = null, record = null, review = null;
    let loading = true, busy = false, destroyed = false, invalidRecord = false, awaitingWallet = false;
    let activeRead = null;

    function listen(target, name, handler) {
        target.addEventListener(name, handler);
        listeners.push(() => target.removeEventListener(name, handler));
    }

    function closeReview() {
        review = null;
        if (session) session.prepared = null;
        ui.reviewDialog.close();
    }

    function isCurrentRead(context) {
        return !destroyed && (!context || (activeRead === context && !context.controller.signal.aborted));
    }

    function cancelRead(context, error) {
        if (activeRead !== context || context.controller.signal.aborted) return;
        context.reject(error);
        context.controller.abort(error);
        session?.invalidate();
        state = null;
        closeReview();
    }

    async function withReadDeadline(action) {
        const context = { controller: new AbortController(), reject: null };
        const deadline = new Promise((_, reject) => { context.reject = reject; });
        activeRead = context;
        const timer = setTimeout(() => cancelRead(context, new Error('La consulta tardó demasiado. Cierra este aviso y vuelve a intentarlo.')), readTimeoutMs);
        try {
            return await Promise.race([Promise.resolve().then(() => action(context)), deadline]);
        } finally {
            clearTimeout(timer);
            if (activeRead === context) activeRead = null;
        }
    }

    function showMessage(message) {
        if (destroyed) return;
        closeReview();
        ui.messageText.textContent = message;
        if (!ui.messageDialog.open) ui.messageDialog.showModal();
    }

    function explainError(error) {
        if (error?.code === 4001) return 'La solicitud fue cancelada en MetaMask.';
        if (error?.code === -32002) return 'Hay una solicitud abierta. Revísala en MetaMask.';
        return error?.message || 'No se pudo completar la operación. Intenta nuevamente.';
    }

    function syncRecord() {
        try { record = session?.record() || null; invalidRecord = false; }
        catch (error) { record = null; invalidRecord = true; showMessage(explainError(error)); }
    }

    function render() {
        if (destroyed) return;
        const waiting = ['signing', 'pending'].includes(record?.state);
        const initialMintConfirmed = state?.phase === 'complete' && record?.kind === 'mint' && record.state === 'confirmed';
        const ready = Boolean(session?.connected && state && !loading && !busy && !waiting && !invalidRecord);
        ui.treasuryAddress.textContent = config?.treasuryAddress || '0x51b2F492dd67862b6A206e71c0B787FeeA4cb933';
        ui.supply.textContent = state?.contractAddress ? state.supply : '—';
        ui.treasuryBalance.textContent = state?.contractAddress ? state.treasuryBalance : '—';
        ui.ethBalance.textContent = state?.ethBalance ?? '—';
        ui.connectionStatus.textContent = loading ? 'Preparando…' : busy ? awaitingWallet ? 'Esperando MetaMask' : 'Consultando…' : waiting ? 'Operación pendiente'
            : state?.phase === 'complete' ? initialMintConfirmed ? 'Emisión inicial completa' : 'Emisión previa detectada'
                : session?.connected ? 'Conectada · Base' : 'Sin conectar';
        ui.connect.disabled = loading || busy || !session || invalidRecord;
        ui.connect.textContent = session?.connected ? 'Actualizar conexión' : 'Conectar MetaMask';
        ui.switchNetwork.hidden = !provider;
        ui.switchNetwork.disabled = loading || busy || !session;
        ui.refresh.disabled = loading || busy;
        ui.refresh.textContent = session ? 'Actualizar' : 'Reintentar';
        ui.reviewDeploy.disabled = !ready || state.phase !== 'deploy';
        ui.reviewGrant.disabled = !ready || state.phase !== 'grant';
        ui.reviewMint.disabled = !ready || state.phase !== 'mint';
        ui.deployStatus.textContent = state?.contractAddress ? 'Confirmado' : 'Pendiente';
        ui.grantStatus.textContent = state?.minter ? 'Habilitada' : 'Pendiente';
        ui.mintStatus.textContent = state?.phase === 'complete' ? initialMintConfirmed ? 'Completada' : 'Ya existe emisión' : 'Pendiente';
        ui.contractPanel.hidden = !state?.contractAddress;
        ui.contractAddress.textContent = state?.contractAddress || '';
        if (state?.contractAddress) ui.contractExplorer.href = `https://basescan.org/address/${state.contractAddress}`;
        ui.operationPanel.hidden = !record;
        ui.operationTitle.textContent = record ? recordStates[record.state] || 'Operación por revisar' : '';
        ui.operationDescription.textContent = record ? operationLabels[record.kind] || 'Operación MX$' : '';
        ui.transactionLink.hidden = !record?.hash;
        if (record?.hash) ui.transactionExplorer.href = `https://basescan.org/tx/${record.hash}`;
        ui.check.hidden = !waiting;
        ui.check.disabled = loading || busy || !session || invalidRecord;
        ui.recovery.hidden = !waiting;
        ui.recover.disabled = loading || busy || !session || !ui.recoveryHash.value.trim() || invalidRecord;
        ui.confirm.disabled = busy || !review || !session?.prepared || !session?.connected || review.needsFunding === true;
    }

    async function run(action, { readOnly = false } = {}) {
        if (loading || busy || destroyed) return;
        busy = true;
        render();
        try { await (readOnly ? withReadDeadline(action) : action()); }
        catch (error) { showMessage(explainError(error)); }
        finally { busy = false; syncRecord(); render(); }
    }

    async function readJson(url, context) {
        const response = await fetcher(url, { cache: 'no-store',
            signal: AbortSignal.any([AbortSignal.timeout(20000), context.controller.signal]) });
        context.controller.signal.throwIfAborted();
        if (!response.ok) throw new Error('No se pudo cargar la configuración de MX$ Mainnet. Actualiza la página.');
        return response.json();
    }

    async function refreshState(context) {
        state = null;
        render();
        const refreshed = await session.refresh();
        if (isCurrentRead(context)) state = refreshed;
    }

    async function loadSession(context) {
        const [settings, compiled] = await Promise.all([readJson('/mainnet-config.json', context), readJson('/mainnet-artifact.json', context)]);
        if (!isCurrentRead(context)) return;
        config = validateMainnetConfig(settings);
        const artifact = validateMainnetArtifact(compiled);
        session = new Session({ rpc, wallet: () => provider, artifact, config, storage,
            onWalletWait: waiting => {
                if (destroyed) return;
                awaitingWallet = waiting;
                render();
            },
            withLock: action => {
                if (!pageWindow.isSecureContext || !pageNavigator.locks?.request) throw new Error('Abre este módulo en localhost o HTTPS para operar con MetaMask.');
                return pageNavigator.locks.request(PILOT_LOCK_KEY, { ifAvailable: true }, lock => {
                    if (!lock) throw new Error('Hay una operación abierta en otra pestaña.');
                    return action();
                });
            },
            onChange: snapshot => {
                if (destroyed) return;
                state = snapshot.state;
                if (!snapshot.connected) closeReview();
                render();
            },
        });
        syncRecord();
        if (!invalidRecord) await refreshState(context);
    }

    function chooseProvider() {
        if (providers.size > 1) throw new Error('Hay más de una extensión MetaMask disponible. Usa la que contiene la cuenta de tesorería.');
        const selected = [...providers.values()][0] || (pageWindow.ethereum?.isMetaMask && !pageWindow.ethereum?.isCoinbaseWallet ? pageWindow.ethereum : null);
        if (!selected) throw new Error('Abre esta página en el navegador donde tienes MetaMask.');
        if (provider !== selected) session.invalidate();
        provider = selected;
    }

    const page = {
        async init() {
            listen(pageWindow, 'eip6963:announceProvider', event => {
                const detail = event.detail;
                if (detail?.info?.rdns === 'io.metamask' && typeof detail.info.uuid === 'string'
                    && typeof detail.provider?.request === 'function') providers.set(detail.info.uuid, detail.provider);
            });
            listen(pageWindow, 'storage', event => {
                if (event.key !== PILOT_STORAGE_KEY && event.key !== null) return;
                session?.invalidate();
                state = null;
                closeReview();
                syncRecord();
                render();
            });
            for (const name of ['connect', 'switchNetwork', 'refresh', 'confirm', 'check', 'recover']) {
                listen(ui[name], 'click', () => { void page[name](); });
            }
            for (const [id, kind] of [['reviewDeploy', 'deploy'], ['reviewGrant', 'grant'], ['reviewMint', 'mint']]) {
                listen(ui[id], 'click', () => { void page.review(kind); });
            }
            listen(ui.cancelReview, 'click', () => { closeReview(); render(); });
            listen(ui.reviewDialog, 'cancel', () => { closeReview(); render(); });
            listen(ui.closeMessage, 'click', () => ui.messageDialog.close());
            listen(ui.recoveryHash, 'input', render);
            pageWindow.dispatchEvent(new Event('eip6963:requestProvider'));
            try {
                await withReadDeadline(loadSession);
            } catch (error) { showMessage(explainError(error)); }
            finally { loading = false; syncRecord(); render(); }
        },
        connect() {
            return run(async () => {
                if (!session) throw new Error('Actualiza la página para cargar MX$ Mainnet.');
                closeReview();
                chooseProvider();
                state = await session.connect();
            });
        },
        switchNetwork() {
            return run(async () => {
                if (!session || !provider) throw new Error('Conecta MetaMask antes de seleccionar la red.');
                closeReview();
                await session.switchNetwork();
                showMessage('Base Mainnet seleccionada. Conecta MetaMask para continuar.');
            });
        },
        refresh() {
            return run(async context => {
                closeReview();
                if (session) await refreshState(context);
                else await loadSession(context);
            }, { readOnly: true });
        },
        review(kind) {
            return run(async context => {
                if (!session?.connected) throw new Error('Conecta la cuenta de tesorería en MetaMask para continuar.');
                if (!Object.hasOwn(operationLabels, kind)) throw new Error('Selecciona un paso válido.');
                closeReview();
                const prepared = await session.review(kind);
                if (!isCurrentRead(context)) return;
                review = prepared;
                ui.reviewTitle.textContent = kind === 'deploy' ? 'Revisa el despliegue' : kind === 'grant' ? 'Revisa el permiso' : 'Revisa la emisión';
                ui.reviewOperation.textContent = operationLabels[kind];
                ui.reviewTreasury.textContent = prepared.adminAddress;
                ui.reviewContract.textContent = prepared.contractAddress || 'Nuevo contrato · Dirección por confirmar';
                ui.reviewAmount.textContent = kind === 'mint' ? '1,000 MX$ a tesorería' : '0 MX$';
                ui.reviewDescription.textContent = descriptions[kind];
                ui.reviewFunding.hidden = prepared.needsFunding !== true;
                ui.reviewDialog.showModal();
            }, { readOnly: true });
        },
        confirm() {
            return run(async () => {
                if (!review || !session?.prepared || !session.connected || review.needsFunding === true) throw new Error('Revisa nuevamente la operación antes de continuar.');
                review = null;
                ui.reviewDialog.close();
                await session.send();
                await session.check();
                await refreshState();
            });
        },
        check() {
            return run(async context => {
                if (!session) throw new Error('Actualiza la página para recuperar la operación.');
                closeReview();
                await session.check();
                if (isCurrentRead(context)) await refreshState(context);
            }, { readOnly: true });
        },
        recover() {
            return run(async context => {
                if (!session) throw new Error('Actualiza la página para recuperar la operación.');
                closeReview();
                await session.recover(ui.recoveryHash.value.trim());
                if (isCurrentRead(context)) await refreshState(context);
            }, { readOnly: true });
        },
        destroy() {
            destroyed = true;
            if (activeRead) cancelRead(activeRead, new Error('La consulta se cerró.'));
            session?.destroy();
            for (const remove of listeners) remove();
        },
    };
    render();
    return page;
}

if (typeof document !== 'undefined' && document.querySelector('[data-mainnet-page]')) {
    void createMainnetPage().init();
}
