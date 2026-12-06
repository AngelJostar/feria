import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { createWalletPage, createWalletReadRpc } from '../web/wallet.mjs';
import { CONTRACT_ADDRESS, LEGACY_CONTRACT_ADDRESS } from './mx-dollar-fixture.mjs';

const artifact = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json', import.meta.url), 'utf8'));
const mainnetArtifact = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
const html = readFileSync(new URL('../web/wallet.html', import.meta.url), 'utf8');
const account = '0x1111111111111111111111111111111111111111';
const word = value => `0x${BigInt(value).toString(16).padStart(64, '0')}`;
const symbol = `0x${'20'.padStart(64, '0')}${'3'.padStart(64, '0')}${'4d5824'.padEnd(64, '0')}`;

class Element extends EventTarget {
    constructor(id = '') { super(); this.id = id; this.value = ''; this.textContent = ''; this.hidden = false; this.disabled = false; this.open = false; this.children = []; }
    append(child) { this.children.push(child); }
    showModal() { this.open = true; }
    close() { this.open = false; }
}

async function setup(t, { sdk = true, sdkLoad = false, sdkLoadGate = null, waitForInit = true,
    config = { chainId: 84532, contractAddress: CONTRACT_ADDRESS, deploymentBlock: 1 }, compiled = artifact, extension = false } = {}) {
    const chainHex = `0x${config.chainId.toString(16)}`;
    const rpcUrl = config.chainId === 8453 ? 'https://mainnet.base.org' : 'https://sepolia.base.org';
    const ui = Object.fromEntries([...html.matchAll(/\bid="([^"]+)"/g)].map(([, id]) => [id, new Element(id)]));
    ui.walletProvider.value = 'coinbase';
    const scripts = [];
    let started;
    const scriptStarted = new Promise(resolve => { started = resolve; });
    const pageDocument = {
        querySelectorAll: () => Object.values(ui), createElement: () => new Element(),
        head: { append: script => {
            assert.equal(script.src, '/coinbase-sdk.js');
            scripts.push(script);
            started();
            queueMicrotask(async () => {
                if (sdkLoadGate) await sdkLoadGate;
                if (sdkLoad) pageWindow.createBaseAccountSDK = createSdk;
                script.dispatchEvent(new Event(sdkLoad ? 'load' : 'error'));
            });
        } },
    };
    const pageWindow = new EventTarget();
    const walletCalls = [], fetchCalls = [], sdkOptions = [], copied = [], rpcWaits = [], rpcWarnings = [];
    const state = { account, chain: chainHex, balance: 500123456n, rpcFailure: false, rpcResponses: [], watchResult: true, connectionError: null, connectionGate: null };
    const provider = new EventEmitter();
    provider.request = async request => {
        walletCalls.push(request);
        switch (request.method) {
            case 'eth_requestAccounts':
                if (state.connectionGate) await state.connectionGate;
                if (state.connectionError) throw state.connectionError;
                return [state.account];
            case 'eth_accounts': return [state.account];
            case 'eth_chainId': return state.chain;
            case 'wallet_switchEthereumChain':
                assert.deepEqual(request.params, [{ chainId: chainHex }]);
                state.chain = chainHex;
                return null;
            case 'wallet_watchAsset':
                if (state.watchResult instanceof Error) throw state.watchResult;
                return state.watchResult;
            default: throw new Error(`Unexpected wallet method ${request.method}`);
        }
    };
    const createSdk = options => {
        sdkOptions.push(options);
        return { getProvider: () => provider };
    };
    if (sdk) pageWindow.createBaseAccountSDK = createSdk;
    const fetcher = async (url, options) => {
        fetchCalls.push({ url, options });
        if (url === '/wallet-config.json') return { ok: true, json: async () => config };
        if (url === '/wallet-artifact.json') return { ok: true, json: async () => compiled };
        assert.equal(url, rpcUrl);
        if (state.rpcFailure) throw new TypeError('Connection interrupted');
        if (state.rpcResponses.length) return state.rpcResponses.shift();
        const request = JSON.parse(options.body);
        let result;
        switch (request.method) {
            case 'eth_chainId': result = chainHex; break;
            case 'eth_blockNumber': result = '0x20'; break;
            case 'eth_getCode':
                assert.deepEqual(request.params, [config.contractAddress, '0x20']);
                result = compiled.deployedBytecode;
                break;
            case 'eth_call': {
                const [call, block] = request.params;
                assert.equal(call.to, config.contractAddress);
                assert.equal(block, '0x20');
                if (call.data === '0x313ce567') result = word(6);
                else if (call.data === '0x95d89b41') result = symbol;
                else {
                    assert.equal(call.data, `0x70a08231${state.account.slice(2).padStart(64, '0')}`);
                    result = word(state.balance);
                }
                break;
            }
            default: throw new Error(`Unexpected RPC method ${request.method}`);
        }
        return { ok: true, json: async () => ({ jsonrpc: '2.0', id: 1, result }) };
    };
    const page = createWalletPage({ document: pageDocument, window: pageWindow,
        navigator: { clipboard: { writeText: async value => { copied.push(value); } } }, fetch: fetcher,
        rpcWait: async delay => rpcWaits.push(delay), rpcWarn: (...details) => rpcWarnings.push(details) });
    t.after(() => page.destroy());
    const ready = page.init();
    if (waitForInit) await ready;
    if (extension) {
        const announcement = new Event('eip6963:announceProvider');
        announcement.detail = { info: { uuid: 'extension-1', name: 'Coinbase Wallet' }, provider };
        pageWindow.dispatchEvent(announcement);
        ui.walletProvider.value = 'extension:extension-1';
        ui.walletProvider.dispatchEvent(new Event('change'));
    }
    return { page, ui, state, provider, pageWindow, walletCalls, fetchCalls, sdkOptions, copied, scripts, ready, scriptStarted, rpcWaits, rpcWarnings };
}

test('opening the wallet page preloads the local SDK with telemetry disabled without requesting accounts or RPC data', async t => {
    const { ui, walletCalls, fetchCalls, sdkOptions, scripts } = await setup(t, { sdk: false, sdkLoad: true });

    assert.deepEqual(walletCalls, []);
    assert.deepEqual(sdkOptions, [{ appName: 'Feria · MX$', appChainIds: [84532], preference: { telemetry: false } }]);
    assert.equal(scripts.length, 1);
    assert.equal(scripts[0].src, '/coinbase-sdk.js');
    assert.deepEqual(fetchCalls.map(call => call.url), ['/wallet-config.json', '/wallet-artifact.json']);
    assert.equal(ui.balance.textContent, '—');
    assert.equal(ui.accountDetails.hidden, true);
    assert.equal(ui.watchAsset.disabled, true);
    assert.equal(ui.refresh.disabled, true);
    assert.equal(ui.connect.disabled, false);
});

test('explicit Coinbase connection displays the exact verified balance and account without sending or signing', async t => {
    const { page, ui, walletCalls, sdkOptions } = await setup(t);

    await page.connect();

    assert.deepEqual(sdkOptions, [{ appName: 'Feria · MX$', appChainIds: [84532], preference: { telemetry: false } }]);
    assert.equal(ui.balance.textContent, '500.123456');
    assert.equal(ui.account.textContent, account);
    assert.equal(ui.contract.textContent, CONTRACT_ADDRESS);
    assert.equal(ui.connectionState.textContent, 'Conectada');
    assert.equal(ui.copyAddress.disabled, false);
    assert.equal(ui.watchAsset.disabled, false);
    assert.ok(walletCalls.every(call => ['eth_requestAccounts', 'eth_accounts', 'eth_chainId'].includes(call.method)));
});

test('an unavailable Coinbase SDK shows a closable message instead of claiming a connection', async t => {
    const { page, ui, walletCalls, scripts } = await setup(t, { sdk: false });
    assert.equal(ui.messageDialog.open, false);
    assert.equal(ui.walletProvider.disabled, false);

    await page.connect();

    assert.equal(ui.messageText.textContent, 'La conexión con Coinbase Wallet todavía no está disponible. Puedes usar una extensión detectada.');
    assert.equal(scripts.length, 1);
    assert.equal(ui.messageDialog.open, true);
    assert.equal(ui.connectionState.textContent, 'Sin conectar');
    assert.equal(ui.balance.textContent, '—');
    assert.deepEqual(walletCalls, []);
    ui.closeMessage.dispatchEvent(new Event('click'));
    assert.equal(ui.messageDialog.open, false);
});

test('an explicit connection requests accounts synchronously after the SDK is prepared', async t => {
    const { page, ui, scripts, sdkOptions, walletCalls } = await setup(t, { sdk: false, sdkLoad: true });
    assert.deepEqual(walletCalls, []);

    const connecting = page.connect();

    assert.equal(walletCalls[0].method, 'eth_requestAccounts');
    await connecting;
    assert.equal(scripts.length, 1);
    assert.equal(scripts[0].src, '/coinbase-sdk.js');
    assert.equal(sdkOptions.length, 1);
    assert.equal(ui.balance.textContent, '500.123456');
});

test('missing deployment configuration cannot connect a wallet or invent a token balance', async t => {
    const { page, ui, walletCalls, sdkOptions, scripts } = await setup(t, { sdk: false, config: { chainId: 84532, contractAddress: null, deploymentBlock: null } });

    await page.connect();

    assert.equal(ui.connect.disabled, true);
    assert.equal(ui.watchAsset.disabled, true);
    assert.equal(ui.copyContract.disabled, true);
    assert.equal(ui.contract.textContent, 'Pendiente de configurar');
    assert.equal(ui.balance.textContent, '—');
    assert.deepEqual(walletCalls, []);
    assert.deepEqual(sdkOptions, []);
    assert.deepEqual(scripts, []);
});

test('discovered extension providers are inert until selected and connected explicitly', async t => {
    const { page, ui, provider, pageWindow, walletCalls, sdkOptions } = await setup(t, { sdk: false });
    const announcement = new Event('eip6963:announceProvider');
    announcement.detail = { info: { uuid: 'extension-1', name: '<img src=x>MetaMask', icon: 'https://untrusted.test/icon.svg' }, provider };
    pageWindow.dispatchEvent(announcement);
    pageWindow.dispatchEvent(announcement);
    assert.equal(ui.walletProvider.children.length, 1);
    assert.equal(ui.walletProvider.children[0].textContent, '<img src=x>MetaMask · Extensión');
    assert.deepEqual(walletCalls, []);
    ui.walletProvider.value = 'extension:extension-1';
    ui.walletProvider.dispatchEvent(new Event('change'));

    await page.connect();

    assert.deepEqual(sdkOptions, []);
    assert.equal(ui.balance.textContent, '500.123456');
    assert.equal(walletCalls.filter(call => call.method === 'eth_requestAccounts').length, 1);
});

test('an extension remains usable while the Coinbase SDK is still loading', async t => {
    let finishSdk;
    const sdkLoadGate = new Promise(resolve => { finishSdk = resolve; });
    t.after(() => finishSdk());
    const { page, ui, provider, pageWindow, walletCalls, ready, scriptStarted } = await setup(t, {
        sdk: false, sdkLoad: true, sdkLoadGate, waitForInit: false,
    });
    await scriptStarted;
    assert.equal(ui.connect.disabled, true);
    assert.equal(ui.walletProvider.disabled, false);
    const announcement = new Event('eip6963:announceProvider');
    announcement.detail = { info: { uuid: 'extension-1', name: 'MetaMask' }, provider };
    pageWindow.dispatchEvent(announcement);
    ui.walletProvider.value = 'extension:extension-1';
    ui.walletProvider.dispatchEvent(new Event('change'));

    assert.equal(ui.connect.disabled, false);
    await page.connect();

    assert.equal(ui.balance.textContent, '500.123456');
    const callsBeforeSdk = walletCalls.length;
    finishSdk();
    await ready;
    assert.equal(ui.balance.textContent, '500.123456');
    assert.equal(walletCalls.length, callsBeforeSdk);
});

test('a different network offers an explicit switch and never changes networks during connection', async t => {
    const { page, ui, state, walletCalls } = await setup(t);
    state.chain = '0x1';

    await page.connect();

    assert.equal(ui.balance.textContent, '—');
    assert.equal(ui.watchAsset.disabled, true);
    assert.equal(ui.switchNetwork.hidden, false);
    assert.equal(walletCalls.filter(call => call.method === 'wallet_switchEthereumChain').length, 0);
    assert.match(ui.messageText.textContent, /Selecciona Base Sepolia/);
    await page.switchNetwork();
    assert.equal(walletCalls.filter(call => call.method === 'wallet_switchEthereumChain').length, 1);
    assert.equal(ui.balance.textContent, '—');
    await page.connect();
    assert.equal(ui.balance.textContent, '500.123456');
});

for (const event of ['accountsChanged', 'chainChanged', 'disconnect']) {
    test(`${event} immediately clears the old address and balance without reconnecting`, async t => {
        const { page, ui, provider, walletCalls } = await setup(t);
        await page.connect();
        const callsBeforeEvent = walletCalls.length;

        provider.emit(event, []);

        assert.equal(ui.balance.textContent, '—');
        assert.equal(ui.account.textContent, '');
        assert.equal(ui.accountDetails.hidden, true);
        assert.equal(ui.refresh.disabled, true);
        assert.equal(ui.watchAsset.disabled, true);
        assert.equal(walletCalls.length, callsBeforeEvent);
    });
}

test('unsupported token import preserves the balance and offers display help without promising manual import', async t => {
    const { page, ui, state, walletCalls } = await setup(t, { extension: true });
    await page.connect();
    state.watchResult = Object.assign(new Error('Requested method not supported'), { code: 4100 });

    await page.watchAsset();

    assert.match(ui.messageText.textContent, /La solicitud para mostrar MX\$ no está disponible/);
    assert.match(ui.messageText.textContent, /Tu saldo permanece en tu dirección/);
    assert.match(ui.messageText.textContent, /Revisa las opciones de activos de tu billetera/);
    assert.doesNotMatch(ui.messageText.textContent, /Solicitud enviada|importarlo manualmente/);
    assert.equal(ui.balance.textContent, '500.123456');
    assert.equal(ui.watchAsset.textContent, 'Ayuda para mostrar MX$');
    assert.deepEqual(walletCalls.find(call => call.method === 'wallet_watchAsset').params, {
        type: 'ERC20', options: { address: CONTRACT_ADDRESS, symbol: 'MX$', decimals: 6 },
    });
    await page.watchAsset();
    assert.equal(walletCalls.filter(call => call.method === 'wallet_watchAsset').length, 1);
});

test('an acknowledged token request asks the user to check the wallet without claiming it is visible', async t => {
    const { page, ui, walletCalls } = await setup(t, { extension: true });
    await page.connect();

    await page.watchAsset();

    assert.equal(ui.messageText.textContent, 'Solicitud enviada a tu billetera. Revisa allí si MX$ aparece en tus activos.');
    assert.equal(ui.watchAsset.textContent, 'Agregar MX$ a mi billetera');
    assert.equal(ui.balance.textContent, '500.123456');
    assert.equal(walletCalls.filter(call => call.method === 'wallet_watchAsset').length, 1);
});

test('Coinbase Passkey offers local help without requesting the unsupported method or claiming native visibility', async t => {
    const { page, ui, state, walletCalls, fetchCalls } = await setup(t, {
        config: { chainId: 8453, contractAddress: LEGACY_CONTRACT_ADDRESS, deploymentBlock: 1 }, compiled: mainnetArtifact,
    });
    state.balance = 100000000n;
    await page.connect();
    const walletCallsBeforeHelp = walletCalls.length, fetchCallsBeforeHelp = fetchCalls.length;
    assert.equal(ui.watchAsset.textContent, 'Ayuda para mostrar MX$');

    await page.watchAsset();

    assert.equal(ui.messageDialog.open, true);
    assert.equal(ui.messageText.textContent, 'Coinbase Wallet no permite agregar MX$ desde esta conexión. Tus tokens permanecen en tu dirección. Para mostrarlos en la app, revisa las opciones de activos de Coinbase Wallet.');
    assert.doesNotMatch(ui.messageText.textContent, /Solicitud enviada|importarlo manualmente/);
    assert.equal(ui.balance.textContent, '100');
    assert.equal(ui.account.textContent, account);
    assert.equal(walletCalls.length, walletCallsBeforeHelp);
    assert.equal(fetchCalls.length, fetchCallsBeforeHelp);
    assert.equal(walletCalls.some(call => call.method === 'wallet_watchAsset'), false);
});

test('copy actions use the connected account and current MX$ contract', async t => {
    const { page, copied, ui } = await setup(t);
    await page.connect();

    await page.copyAddress();
    await page.copyContract();

    assert.deepEqual(copied, [account, CONTRACT_ADDRESS]);
    assert.equal(ui.messageText.textContent, 'Contrato copiado.');
});

test('a failed balance refresh removes stale amounts and reports the failure in a popup', async t => {
    const { page, ui, state } = await setup(t);
    await page.connect();
    state.rpcFailure = true;

    await page.refresh();

    assert.equal(ui.balance.textContent, '—');
    assert.equal(ui.watchAsset.disabled, true);
    assert.equal(ui.messageDialog.open, true);
    assert.match(ui.messageText.textContent, /No se pudo consultar Base Sepolia/);
});

test('a rejected connection stays disconnected and does not expose an address', async t => {
    const { page, ui, state } = await setup(t);
    state.connectionError = Object.assign(new Error('User rejected'), { code: 4001 });

    await page.connect();

    assert.equal(ui.connectionState.textContent, 'Sin conectar');
    assert.equal(ui.account.textContent, '');
    assert.equal(ui.balance.textContent, '—');
    assert.equal(ui.messageText.textContent, 'Cancelaste la solicitud en tu billetera.');
});

test('repeated connection clicks do not open duplicate wallet prompts', async t => {
    const { page, state, walletCalls } = await setup(t);
    let finish;
    state.connectionGate = new Promise(resolve => { finish = resolve; });

    const first = page.connect();
    const second = page.connect();
    assert.equal(walletCalls.filter(call => call.method === 'eth_requestAccounts').length, 1);
    finish();
    await Promise.all([first, second]);

    assert.equal(walletCalls.filter(call => call.method === 'eth_requestAccounts').length, 1);
});

test('local disconnection removes wallet listeners and clears the displayed account without a wallet request', async t => {
    const { page, ui, provider, walletCalls } = await setup(t);
    await page.connect();
    const requestsBeforeDisconnect = walletCalls.length;

    page.disconnect();

    assert.equal(ui.balance.textContent, '—');
    assert.equal(ui.account.textContent, '');
    assert.equal(ui.disconnect.hidden, true);
    assert.equal(walletCalls.length, requestsBeforeDisconnect);
    for (const event of ['accountsChanged', 'chainChanged', 'disconnect']) assert.equal(provider.listenerCount(event), 0);
});

test('Mainnet uses its own SDK chain, RPC, token metadata and display help without relabeling test balances', async t => {
    const { page, ui, state, walletCalls, fetchCalls, sdkOptions } = await setup(t, {
        config: { chainId: 8453, contractAddress: LEGACY_CONTRACT_ADDRESS, deploymentBlock: 1,
            rpcUrl: 'https://untrusted.example', networkName: 'Base Sepolia' },
        compiled: mainnetArtifact, extension: true,
    });
    assert.deepEqual(sdkOptions, [{ appName: 'Feria · MX$', appChainIds: [8453], preference: { telemetry: false } }]);
    assert.equal(ui.networkBadge.textContent, 'Base Mainnet');
    assert.equal(ui.networkDetails.textContent, 'Base Mainnet · 8453');
    assert.equal(ui.walletIntro.textContent, 'Tu cuenta y tu saldo de MX$.');
    assert.match(ui.networkDisclosure.textContent, /Precio variable, sin respaldo 1 a 1/);
    assert.doesNotMatch(ui.networkDisclosure.textContent, /prueba/);
    assert.equal(ui.switchNetwork.textContent, 'Usar Base Mainnet');
    assert.deepEqual(walletCalls, []);
    state.balance = 0n;
    await page.connect();
    assert.equal(ui.balance.textContent, '0');
    assert.equal(ui.balanceState.textContent, 'Base Mainnet');
    assert.equal(ui.contract.textContent, LEGACY_CONTRACT_ADDRESS);
    assert.ok(fetchCalls.filter(call => call.options.method === 'POST').every(call => call.url === 'https://mainnet.base.org'));
    state.watchResult = Object.assign(new Error('Unsupported'), { code: 4200 });
    await page.watchAsset();
    assert.match(ui.messageText.textContent, /red Base Mainnet/);
    assert.doesNotMatch(ui.messageText.textContent, /Sepolia/);
    assert.deepEqual(walletCalls.find(call => call.method === 'wallet_watchAsset').params.options, {
        address: LEGACY_CONTRACT_ADDRESS, symbol: 'MX$', decimals: 6,
    });
    assert.ok(walletCalls.every(call => ['eth_requestAccounts', 'eth_accounts', 'eth_chainId', 'wallet_watchAsset'].includes(call.method)));
});

test('a Mainnet screen rejects a testnet artifact before initializing or connecting Coinbase', async t => {
    const { page, ui, sdkOptions, walletCalls } = await setup(t, {
        config: { chainId: 8453, contractAddress: LEGACY_CONTRACT_ADDRESS, deploymentBlock: 1 },
    });
    assert.equal(ui.connect.disabled, true);
    assert.equal(ui.balance.textContent, '—');
    assert.equal(ui.messageDialog.open, true);
    await page.connect();
    assert.deepEqual(sdkOptions, []);
    assert.deepEqual(walletCalls, []);
});

test('Mainnet connection on Sepolia offers an explicit Mainnet switch and clears any stale amount', async t => {
    const { page, ui, state, walletCalls } = await setup(t, {
        config: { chainId: 8453, contractAddress: LEGACY_CONTRACT_ADDRESS, deploymentBlock: 1 }, compiled: mainnetArtifact,
    });
    state.chain = '0x14a34';
    await page.connect();
    assert.equal(ui.balance.textContent, '—');
    assert.match(ui.messageText.textContent, /Selecciona Base Mainnet/);
    assert.equal(walletCalls.some(call => call.method === 'wallet_switchEthereumChain'), false);
    await page.switchNetwork();
    assert.deepEqual(walletCalls.find(call => call.method === 'wallet_switchEthereumChain').params, [{ chainId: '0x2105' }]);
    await page.connect();
    assert.equal(ui.balanceState.textContent, 'Base Mainnet');
    assert.equal(ui.balance.textContent, '500.123456');
});

test('temporary Mainnet rate limiting recovers the balance and allows an explicit token display request', async t => {
    const { page, ui, state, walletCalls, fetchCalls, rpcWaits } = await setup(t, {
        config: { chainId: 8453, contractAddress: LEGACY_CONTRACT_ADDRESS, deploymentBlock: 1 }, compiled: mainnetArtifact, extension: true,
    });
    state.rpcResponses.push({ ok: false, status: 429 });

    await page.connect();
    await page.watchAsset();

    assert.equal(ui.balance.textContent, '500.123456');
    assert.equal(ui.balanceState.textContent, 'Base Mainnet');
    assert.match(ui.messageText.textContent, /Solicitud enviada/);
    assert.equal(walletCalls.filter(call => call.method === 'wallet_watchAsset').length, 1);
    const reads = fetchCalls.filter(call => call.options.method === 'POST');
    assert.equal(reads[0].options.body, reads[1].options.body);
    assert.ok(reads.every(call => call.url === 'https://mainnet.base.org'));
    assert.ok(rpcWaits.includes(1000));
    assert.ok(rpcWaits.includes(200));
});

test('persistent Mainnet rate limiting clears the balance and never asks to add a token until a fresh read succeeds', async t => {
    const { page, ui, state, walletCalls, fetchCalls } = await setup(t, {
        config: { chainId: 8453, contractAddress: LEGACY_CONTRACT_ADDRESS, deploymentBlock: 1 }, compiled: mainnetArtifact, extension: true,
    });
    await page.connect();
    const readsBeforeFailure = fetchCalls.length;
    state.rpcResponses.push(...Array.from({ length: 3 }, () => ({ ok: false, status: 429 })));

    await page.watchAsset();

    assert.equal(ui.balance.textContent, '—');
    assert.equal(ui.watchAsset.disabled, true);
    assert.match(ui.messageText.textContent, /No se pudo consultar Base Mainnet/);
    assert.equal(fetchCalls.length - readsBeforeFailure, 3);
    assert.equal(walletCalls.some(call => call.method === 'wallet_watchAsset'), false);
    await page.refresh();
    assert.equal(ui.balance.textContent, '500.123456');
    assert.equal(ui.watchAsset.disabled, false);
});

const readConfig = { chainId: 8453, contractAddress: LEGACY_CONTRACT_ADDRESS, deploymentBlock: 1 };
const rpcResult = result => ({ ok: true, json: async () => ({ result }) });

test('Mainnet read retries respect bounded Retry-After seconds and dates without changing the request', async () => {
    const now = Date.parse('2026-12-05T16:00:00Z');
    for (const [header, expected] of [[undefined, [1000, 2000]], ['2', [2000, 2000]],
        ['Sat, 05 Dec 2026 16:00:03 GMT', [3000, 3000]], ['0', [200, 200]]]) {
        const calls = [], waits = [];
        const rpc = createWalletReadRpc({ config: readConfig, now: () => now, wait: async delay => waits.push(delay), warn: () => {},
            fetch: async (url, options) => {
                calls.push({ url, body: options.body });
                return calls.length <= 2 ? { ok: false, status: 429, headers: { get: () => header } } : rpcResult(word(100000000));
            } });

        assert.equal(await rpc('eth_call', [{ to: LEGACY_CONTRACT_ADDRESS, data: '0x1234' }, '0x20']), word(100000000));

        assert.deepEqual(waits, expected);
        assert.equal(calls.length, 3);
        assert.ok(calls.every(call => call.url === 'https://mainnet.base.org' && call.body === calls[0].body));
        assert.equal(JSON.parse(calls[0].body).params[1], '0x20');
    }
});

test('temporary missing-block errors retry only the same fixed-block request', async () => {
    const bodies = [], waits = [];
    const rpc = createWalletReadRpc({ config: readConfig, wait: async delay => waits.push(delay), warn: () => {},
        fetch: async (_, options) => {
            bodies.push(options.body);
            return bodies.length <= 2
                ? { ok: true, json: async () => ({ error: { code: -32001, message: 'block not found: 0x20' } }) }
                : rpcResult('0x1234');
        } });

    assert.equal(await rpc('eth_getCode', [LEGACY_CONTRACT_ADDRESS, '0x20']), '0x1234');

    assert.deepEqual(waits, [250, 500]);
    assert.equal(new Set(bodies).size, 1);
    assert.deepEqual(JSON.parse(bodies[0]).params, [LEGACY_CONTRACT_ADDRESS, '0x20']);
});

test('permanent errors and long Retry-After values fail without retrying or dispatching the queued batch', async () => {
    for (const response of [
        { ok: false, status: 429, headers: { get: () => '6' } },
        { ok: false, status: 503 },
        { ok: true, json: async () => ({ error: { code: -32001, message: 'execution reverted' } }) },
        { ok: true, json: async () => ({ error: { code: -32000, message: 'block not found' } }) },
        { ok: true, json: async () => ({ jsonrpc: '2.0' }) },
    ]) {
        let calls = 0;
        const waits = [];
        const rpc = createWalletReadRpc({ config: readConfig, wait: async delay => waits.push(delay), warn: () => {},
            fetch: async () => { calls++; return response; } });

        const results = await Promise.allSettled([rpc('eth_chainId'), rpc('eth_blockNumber')]);

        assert.ok(results.every(result => result.status === 'rejected'));
        assert.equal(calls, 1);
        assert.deepEqual(waits, []);
    }
});

test('Mainnet reads wait for the preceding response body before dispatching the next request', async () => {
    let release, started;
    const gate = new Promise(resolve => { release = resolve; });
    const reading = new Promise(resolve => { started = resolve; });
    const calls = [], waits = [];
    const rpc = createWalletReadRpc({ config: readConfig, wait: async delay => waits.push(delay), warn: () => {},
        fetch: async (_, options) => {
            calls.push(JSON.parse(options.body).method);
            return { ok: true, json: async () => {
                if (calls.length === 1) { started(); await gate; }
                return { result: '0x2105' };
            } };
        } });
    const first = rpc('eth_chainId'), second = rpc('eth_blockNumber');
    await reading;
    assert.deepEqual(calls, ['eth_chainId']);

    release();
    await Promise.all([first, second]);

    assert.deepEqual(calls, ['eth_chainId', 'eth_blockNumber']);
    assert.deepEqual(waits, [200]);
});

test('the total read deadline includes fetch, response bodies and retry waits even when they ignore cancellation', async () => {
    for (const phase of ['fetch', 'body', 'retry']) {
        let release;
        const gate = new Promise(resolve => { release = resolve; });
        const signals = [];
        let calls = 0;
        const rpc = createWalletReadRpc({ config: readConfig, timeoutMs: 15, wait: () => gate, warn: () => {},
            fetch: async (_, options) => {
                calls++;
                signals.push(options.signal);
                if (phase === 'fetch') await gate;
                if (phase === 'retry') return { ok: false, status: 429 };
                return { ok: true, json: async () => { if (phase === 'body') await gate; return { result: '0x2105' }; } };
            } });

        const results = await Promise.allSettled([rpc('eth_chainId'), rpc('eth_blockNumber')]);

        assert.ok(results.every(result => result.status === 'rejected'));
        assert.equal(calls, 1);
        assert.equal(signals[0].aborted, true);
        release();
        await Promise.resolve();
        await Promise.resolve();
        assert.equal(calls, 1);
    }
});

test('the read transport refuses wallet operations and never retries or changes the Sepolia endpoint', async () => {
    const calls = [], waits = [];
    const rpc = createWalletReadRpc({ config: { chainId: 84532, contractAddress: CONTRACT_ADDRESS, deploymentBlock: 1 },
        wait: async delay => waits.push(delay), warn: () => {},
        fetch: async (url, options) => { calls.push({ url, body: options.body }); return { ok: false, status: 429 }; } });

    for (const method of ['wallet_watchAsset', 'eth_requestAccounts', 'wallet_switchEthereumChain', 'eth_sendTransaction', 'personal_sign']) {
        await assert.rejects(rpc(method), /solo admite consultas/);
    }
    assert.equal(calls.length, 0);
    await assert.rejects(rpc('eth_chainId'), /Base Sepolia/);

    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, 'https://sepolia.base.org');
    assert.deepEqual(waits, []);
});
