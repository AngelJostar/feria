import { validateWalletArtifact, validateWalletConfig } from './wallet-network.mjs';
import { WalletClient } from './wallet-client.mjs';

const unsupportedAssetMessage = config => `La solicitud para mostrar MX$ no está disponible en esta conexión. Tu saldo permanece en tu dirección en la red ${config.networkName}. Revisa las opciones de activos de tu billetera.`;
const coinbaseAssetHelp = 'Coinbase Wallet no permite agregar MX$ desde esta conexión. Tus tokens permanecen en tu dirección. Para mostrarlos en la app, revisa las opciones de activos de Coinbase Wallet.';
const coinbaseUnavailable = 'La conexión con Coinbase Wallet todavía no está disponible. Puedes usar una extensión detectada.';

export function createWalletReadRpc({ config, fetch: fetcher = globalThis.fetch,
    wait = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds)),
    now = Date.now, timeoutMs = 20000, warn = (message, details) => console.warn(message, details),
} = {}) {
    const network = validateWalletConfig(config);
    const readMethods = new Set(['eth_chainId', 'eth_blockNumber', 'eth_getCode', 'eth_call']);
    let queue = Promise.resolve(), hasRead = false, generation = 0;

    function failure(method, details = {}) {
        warn('MX$ Wallet: consulta de red fallida', { method, ...details });
        return new Error(`No se pudo consultar ${network.networkName}. Intenta actualizar.`);
    }

    async function read(method, body, signal) {
        let limitedRetries = 0, missingBlockRetries = 0;
        for (;;) {
            signal.throwIfAborted();
            const response = await fetcher(network.rpcUrl, {
                method: 'POST', cache: 'no-store', headers: { 'Content-Type': 'application/json' }, body, signal,
            });
            signal.throwIfAborted();
            if (!response.ok) {
                if (!network.testnet && response.status === 429 && limitedRetries < 2) {
                    const retryAfter = response.headers?.get('retry-after');
                    const seconds = typeof retryAfter === 'string' && /^\d+$/.test(retryAfter) ? Number(retryAfter) * 1000 : NaN;
                    const dateDelay = retryAfter ? Date.parse(retryAfter) - now() : NaN;
                    const requestedDelay = Number.isFinite(seconds) ? seconds : dateDelay;
                    const delay = Number.isFinite(requestedDelay) ? Math.max(200, requestedDelay) : [1000, 2000][limitedRetries];
                    if (delay <= 5000) {
                        limitedRetries++;
                        await wait(delay);
                        signal.throwIfAborted();
                        continue;
                    }
                }
                throw failure(method, { status: response.status });
            }
            const data = await response.json();
            signal.throwIfAborted();
            if (!network.testnet && data?.error?.code === -32001
                && typeof data.error.message === 'string' && /\bblock not found\b/i.test(data.error.message)
                && missingBlockRetries < 2) {
                await wait([250, 500][missingBlockRetries++]);
                signal.throwIfAborted();
                continue;
            }
            if (!data || data.error || !Object.hasOwn(data, 'result')) {
                throw failure(method, { code: Number.isInteger(data?.error?.code) ? data.error.code : null });
            }
            return data.result;
        }
    }

    return function rpc(method, params = []) {
        if (!readMethods.has(method)) return Promise.reject(new Error('La conexión pública solo admite consultas de saldo.'));
        const body = JSON.stringify({ jsonrpc: '2.0', id: 1, method, params });
        const version = generation;
        const controller = new AbortController();
        let timer;
        const deadline = new Promise((_, reject) => {
            timer = setTimeout(() => {
                const error = failure(method, { timeout: true });
                controller.abort(error);
                reject(error);
            }, timeoutMs);
        });
        const query = async () => {
            controller.signal.throwIfAborted();
            if (version !== generation) throw new Error(`No se pudo consultar ${network.networkName}. Intenta actualizar.`);
            if (!network.testnet && hasRead) await wait(200);
            controller.signal.throwIfAborted();
            if (version !== generation) throw new Error(`No se pudo consultar ${network.networkName}. Intenta actualizar.`);
            hasRead = true;
            return read(method, body, controller.signal);
        };
        const operation = network.testnet ? query() : queue.then(query);
        const result = Promise.race([operation, deadline]).catch(error => {
            if (!network.testnet && version === generation) generation++;
            controller.abort(error);
            throw error;
        }).finally(() => clearTimeout(timer));
        if (!network.testnet) queue = result.catch(() => {});
        return result;
    };
}

export function createWalletPage({
    document: pageDocument = globalThis.document,
    window: pageWindow = globalThis.window,
    navigator: pageNavigator = globalThis.navigator,
    fetch: fetcher = globalThis.fetch,
    Client = WalletClient,
    rpcWait, rpcWarn, rpcTimeoutMs = 20000,
} = {}) {
    const ui = Object.fromEntries([...pageDocument.querySelectorAll('[id]')].map(element => [element.id, element]));
    const providers = new Map();
    const listeners = [];
    let config, artifact, client, sdkProvider, readRpc;
    let loading = true, sdkLoading = false, busy = false, destroyed = false, revision = 0, wrongNetwork = false, watchAssetUnsupported = false;

    function listen(target, name, callback) {
        target.addEventListener(name, callback);
        listeners.push(() => target.removeEventListener(name, callback));
    }

    function showMessage(message) {
        if (destroyed) return;
        ui.messageText.textContent = message;
        if (!ui.messageDialog.open) ui.messageDialog.showModal();
    }

    function render() {
        if (destroyed) return;
        const account = client?.account;
        const state = client?.state;
        ui.balance.textContent = state?.balance ?? '—';
        ui.balanceState.textContent = state ? config.networkLabel : 'Saldo por consultar';
        ui.networkBadge.textContent = config?.networkLabel || 'Red por consultar';
        ui.networkDetails.textContent = config ? `${config.networkName} · ${config.chainId}` : 'Por consultar';
        ui.walletIntro.textContent = config?.testnet ? 'Tu cuenta y tu saldo de prueba.' : 'Tu cuenta y tu saldo de MX$.';
        ui.networkDisclosure.textContent = !config ? '' : config.testnet
            ? 'Prototipo en Base Sepolia. Tokens de prueba sin valor monetario.'
            : 'MX$ en Base Mainnet. Precio variable, sin respaldo 1 a 1 ni canje garantizado por pesos.';
        ui.switchNetwork.textContent = config ? `Usar ${config.networkName}` : 'Seleccionar red';
        ui.account.textContent = account || '';
        ui.accountDetails.hidden = !account;
        ui.contract.textContent = config?.contractAddress || 'Pendiente de configurar';
        ui.connectionState.textContent = loading ? 'Preparando…' : !config?.contractAddress ? 'Contrato pendiente'
            : wrongNetwork ? `Selecciona ${config.networkName}` : client?.connected ? 'Conectada' : 'Sin conectar';
        ui.walletProvider.disabled = loading || busy;
        const preparingCoinbase = sdkLoading && ui.walletProvider.value === 'coinbase';
        ui.connect.disabled = loading || busy || !config?.contractAddress || preparingCoinbase;
        ui.connect.textContent = busy ? 'Espera un momento…' : preparingCoinbase ? 'Preparando Coinbase Wallet…'
            : ui.walletProvider.value === 'coinbase' ? 'Conectar Coinbase Wallet' : 'Conectar billetera';
        ui.refresh.disabled = loading || busy || !client?.connected || wrongNetwork;
        ui.copyAddress.disabled = busy || !account;
        ui.copyContract.disabled = busy || !config?.contractAddress;
        ui.disconnect.hidden = !client;
        ui.disconnect.disabled = busy;
        ui.switchNetwork.hidden = !client;
        ui.switchNetwork.disabled = busy;
        ui.watchAsset.disabled = loading || busy || !state || wrongNetwork;
        ui.watchAsset.textContent = ui.walletProvider.value === 'coinbase' || watchAssetUnsupported ? 'Ayuda para mostrar MX$' : 'Agregar MX$ a mi billetera';
    }

    async function run(action) {
        if (loading || busy || destroyed) return;
        busy = true;
        render();
        try {
            await action();
        } catch (error) {
            if (error?.code === 'WRONG_CHAIN') wrongNetwork = true;
            showMessage(error?.code === 4001 ? 'Cancelaste la solicitud en tu billetera.' : error?.message || 'No se pudo completar la solicitud. Intenta nuevamente.');
        } finally {
            busy = false;
            render();
        }
    }

    async function readJson(url, options = {}) {
        const response = await fetcher(url, { cache: 'no-store', ...options, signal: AbortSignal.timeout(20000) });
        if (!response.ok) throw new Error('No se pudo cargar la conexión de MX$. Actualiza la página e intenta nuevamente.');
        return response.json();
    }

    async function rpc(method, params = []) {
        if (!readRpc) throw new Error('La red de MX$ todavía no está configurada.');
        return readRpc(method, params);
    }

    function resetClient() {
        revision++;
        client?.destroy();
        client = undefined;
        wrongNetwork = false;
        watchAssetUnsupported = false;
        render();
    }

    async function loadCoinbaseSdk() {
        if (typeof pageWindow.createBaseAccountSDK === 'function') return;
        await new Promise((resolve, reject) => {
            const script = pageDocument.createElement('script');
            script.src = '/coinbase-sdk.js';
            script.async = true;
            const timeout = setTimeout(() => finish(false), 20000);
            function finish(loaded) {
                clearTimeout(timeout);
                if (loaded && typeof pageWindow.createBaseAccountSDK === 'function') resolve();
                else { script.remove?.(); reject(new Error(coinbaseUnavailable)); }
            }
            script.addEventListener('load', () => finish(true), { once: true });
            script.addEventListener('error', () => finish(false), { once: true });
            pageDocument.head.append(script);
        });
    }

    function selectedProvider() {
        if (ui.walletProvider.value !== 'coinbase') {
            const provider = providers.get(ui.walletProvider.value)?.provider;
            if (!provider) throw new Error('Esta billetera ya no está disponible. Selecciona otra opción.');
            return provider;
        }
        if (!sdkProvider) throw new Error(coinbaseUnavailable);
        return sdkProvider;
    }

    const page = {
        async init() {
            listen(pageWindow, 'eip6963:announceProvider', event => {
                const detail = event.detail;
                if (!detail?.info || typeof detail.info.uuid !== 'string' || !detail.info.uuid || detail.info.uuid.length > 100
                    || typeof detail.info.name !== 'string' || typeof detail.provider?.request !== 'function') return;
                const key = `extension:${detail.info.uuid}`;
                if (providers.has(key)) return;
                providers.set(key, detail);
                const option = pageDocument.createElement('option');
                option.value = key;
                option.textContent = `${detail.info.name.slice(0, 60)} · Extensión`;
                ui.walletProvider.append(option);
            });
            listen(ui.walletProvider, 'change', () => { if (!busy) resetClient(); });
            for (const name of ['connect', 'refresh', 'switchNetwork', 'watchAsset', 'copyAddress', 'copyContract', 'disconnect']) {
                listen(ui[name], 'click', () => { void page[name](); });
            }
            listen(ui.closeMessage, 'click', () => ui.messageDialog.close());
            pageWindow.dispatchEvent(new Event('eip6963:requestProvider'));
            try {
                const [configuration, compiled] = await Promise.all([readJson('/wallet-config.json'), readJson('/wallet-artifact.json')]);
                if (destroyed) return;
                const validatedConfig = validateWalletConfig(configuration);
                artifact = validateWalletArtifact(compiled, validatedConfig);
                config = validatedConfig;
                readRpc = createWalletReadRpc({ config, fetch: fetcher, wait: rpcWait, warn: rpcWarn, timeoutMs: rpcTimeoutMs });
                loading = false;
                if (config.contractAddress) {
                    sdkLoading = true;
                    render();
                    try {
                        await loadCoinbaseSdk();
                        if (destroyed) return;
                        const provider = pageWindow.createBaseAccountSDK({
                            appName: 'Feria · MX$', appChainIds: [config.chainId], preference: { telemetry: false },
                        }).getProvider();
                        if (typeof provider?.request === 'function') sdkProvider = provider;
                    } catch {
                        sdkProvider = undefined;
                    } finally { sdkLoading = false; }
                }
            } catch {
                showMessage('No se pudo cargar la configuración de MX$. Actualiza la página e intenta nuevamente.');
            } finally {
                loading = false;
                render();
            }
        },
        connect() {
            return run(async () => {
                if (!config?.contractAddress) throw new Error('MX$ estará disponible después de activar su contrato.');
                const provider = selectedProvider();
                resetClient();
                const currentRevision = revision;
                client = new Client({ provider, rpc, artifact, config, onChange: () => {
                    if (currentRevision === revision) render();
                } });
                await client.connect();
                wrongNetwork = false;
            });
        },
        refresh() {
            return run(async () => {
                if (!client) throw new Error('Conecta tu billetera para consultar el saldo.');
                await client.refresh();
                wrongNetwork = false;
            });
        },
        switchNetwork() {
            return run(async () => {
                if (!client) throw new Error('Conecta tu billetera para elegir la red.');
                await client.switchNetwork();
                wrongNetwork = false;
                showMessage(`${config.networkName} seleccionada. Conecta tu billetera para consultar el saldo.`);
            });
        },
        watchAsset() {
            return run(async () => {
                if (ui.walletProvider.value === 'coinbase') { showMessage(coinbaseAssetHelp); return; }
                if (watchAssetUnsupported) { showMessage(unsupportedAssetMessage(config)); return; }
                if (!client) throw new Error('Conecta tu billetera para agregar MX$.');
                const result = await client.watchAsset();
                if (!result.supported) {
                    watchAssetUnsupported = true;
                    showMessage(unsupportedAssetMessage(config));
                } else {
                    showMessage(result.requested ? 'Solicitud enviada a tu billetera. Revisa allí si MX$ aparece en tus activos.' : 'La billetera no agregó MX$. Puedes intentarlo nuevamente.');
                }
            });
        },
        copyAddress() {
            return run(async () => {
                if (!client?.account) throw new Error('Conecta tu billetera para copiar la dirección.');
                if (!pageNavigator.clipboard?.writeText) throw new Error('No se pudo copiar. Selecciona y copia la dirección de tu cuenta.');
                try { await pageNavigator.clipboard.writeText(client.account); }
                catch { throw new Error('No se pudo copiar. Selecciona y copia la dirección de tu cuenta.'); }
                showMessage('Dirección copiada.');
            });
        },
        copyContract() {
            return run(async () => {
                if (!config?.contractAddress) throw new Error('MX$ estará disponible después de activar su contrato.');
                if (!pageNavigator.clipboard?.writeText) throw new Error('No se pudo copiar. Selecciona y copia el contrato mostrado.');
                try { await pageNavigator.clipboard.writeText(config.contractAddress); }
                catch { throw new Error('No se pudo copiar. Selecciona y copia el contrato mostrado.'); }
                showMessage('Contrato copiado.');
            });
        },
        disconnect() { if (!busy) resetClient(); },
        destroy() {
            destroyed = true;
            resetClient();
            for (const remove of listeners) remove();
        },
    };
    render();
    return page;
}

if (typeof document !== 'undefined' && document.querySelector('[data-wallet-page]')) {
    void createWalletPage().init();
}
