import { CONTRACT_ADDRESS } from './mx-dollar-fixture.mjs';
const TREASURY_STORAGE_KEY = treasuryStorageKey(CONTRACT_ADDRESS);
import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { createMxDollarAdministration, displayAmount } from '../../js/mx-dollar-admin.js';
import { ADMIN_ADDRESS } from '../web/deployment.mjs';
import { treasuryStorageKey } from '../web/treasury-session.mjs';
import { artifact, hash, recipient, setup } from './treasury-fixtures.mjs';

const routes = {
    show: '/mx-dollar/state', artifact: '/mx-dollar/artifact', sync: '/mx-dollar/sync',
    reserve: '/mx-dollar/reserve', redemption: '/mx-dollar/redemption', cancelRedemption: '/mx-dollar/redemption/__ID__/cancel',
};
const response = (data, status = 200) => ({ ok: status < 400, status, json: async () => structuredClone(data) });

async function page(t, contractAddress = CONTRACT_ADDRESS, networkOptions = {}) {
    const originals = new Map();
    const provide = (name, value) => {
        originals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    };
    const chain = setup(undefined, undefined, { ...networkOptions, ...(contractAddress ? { contractAddress } : {}) });
    const chainId = networkOptions.chainId ?? 84532;
    const rpcUrl = chainId === 8453 ? 'https://mainnet.base.org' : 'https://sepolia.base.org';
    const wallet = chain.session.wallet();
    const providerRequests = [];
    const provider = Object.assign(new EventEmitter(), {
        isMetaMask: true,
        request: async request => {
            providerRequests.push(request);
            if (request.method === 'wallet_switchEthereumChain') {
                chain.state.chain = request.params[0].chainId;
                return null;
            }
            return request.method === 'eth_requestAccounts' ? [chain.state.account] : wallet.request(request);
        },
    });
    const document = Object.assign(new EventTarget(), { visibilityState: 'visible', querySelector: () => ({ content: 'test-csrf' }) });
    const window = Object.assign(new EventTarget(), { isSecureContext: true, ethereum: provider });
    const dialog = () => ({ open: false, showModal() { this.open = true; }, close() { this.open = false; } });
    const posts = [];
    const rpcRequests = [];
    const retryDelays = [];
    const readDelays = [];
    const timers = new Set();
    const handlers = {};
    const data = {
        network: { chainId, contractAddress },
        chain: { available: true, supply: '1000', treasuryBalance: '500', circulating: '500', paused: false },
        indexing: { complete: true, issued: '1000', burned: '0' },
        history: [{ id: 'event-1', type: 'transfer', amount: '500', from: ADMIN_ADDRESS, to: recipient, transactionHash: hash, blockNumber: 16 }],
        customers: [{ id: 'customer-1', name: 'Denisse', username: 'denisse', address: recipient }],
        reserve: { balance: '1000.00', entries: [] }, redemptions: [],
    };
    if (!contractAddress) {
        data.chain = { available: false };
        data.indexing = { configured: false, complete: false };
        data.history = [];
    }
    let nextId = 0;
    provide('document', document);
    provide('window', window);
    provide('navigator', { locks: { request: async (_key, _options, callback) => chain.shared.withLock(() => callback({})) } });
    provide('localStorage', chain.shared.storage);
    provide('crypto', { randomUUID: () => `00000000-0000-4000-8000-${String(++nextId).padStart(12, '0')}` });
    provide('setTimeout', (callback, delay) => {
        if (delay === 200 && chainId === 8453) {
            readDelays.push(delay);
        } else if (delay !== 150) {
            assert.ok(networkOptions.rpcRetryDelays?.includes(delay), `unexpected retry delay ${delay}`);
            retryDelays.push(delay);
        }
        queueMicrotask(callback);
        return 1;
    });
    provide('setInterval', (callback, delay) => { assert.equal(delay, 15000); timers.add(callback); return callback; });
    provide('clearInterval', callback => timers.delete(callback));
    provide('fetch', async (url, options) => {
        if (url === rpcUrl) {
            rpcRequests.push({ url, body: options.body });
            const custom = await handlers[rpcUrl]?.(options);
            if (custom) return custom;
            const request = JSON.parse(options.body);
            return response({ jsonrpc: '2.0', id: request.id, result: await chain.session.rpc(request.method, request.params) });
        }
        assert.ok(Object.values(routes).includes(url), `unexpected HTTP request ${url}`);
        assert.equal(options.credentials, 'same-origin');
        assert.equal(options.headers['X-CSRF-TOKEN'], 'test-csrf');
        if (options.method === 'POST') posts.push({ url, payload: JSON.parse(options.body) });
        if (handlers[url]) return handlers[url](options);
        if (url === routes.artifact) return response(networkOptions.artifact ?? artifact);
        if (url === routes.show || url === routes.sync) return response(data);
        return response({});
    });
    const view = createMxDollarAdministration({ routes, contractAddress, chainId, rpcUrl });
    view.$refs = { reviewDialog: dialog(), messageDialog: dialog(), unsignedRecoveryDialog: dialog() };
    view.$nextTick = callback => callback();
    t.after(() => {
        view.destroy();
        for (const [name, descriptor] of originals) {
            if (descriptor) Object.defineProperty(globalThis, name, descriptor);
            else delete globalThis[name];
        }
    });
    await view.init();
    assert.equal(view.message, '');
    assert.equal(timers.size, contractAddress ? 1 : 0);
    return { view, chain, provider, providerRequests, document, window, posts, handlers, data, rpcRequests, retryDelays, readDelays, rpcUrl, timers };
}

test('MX$ presentation preserves six decimal places beyond JavaScript safe integer limits', () => {
    assert.equal(displayAmount('9007199254740993.123456'), '9,007,199,254,740,993.123456');
    assert.equal(displayAmount('0.000001'), '0.000001');
    assert.equal(displayAmount('0'), '0');
    for (const unknown of [null, undefined, '', 0, NaN, Infinity, '1e6', '-1', '1,000']) {
        assert.equal(displayAmount(unknown), '—');
    }
});

test('Mainnet administration reviews a real mint on chain 8453 without submitting it or using Sepolia storage', async t => {
    const contractAddress = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';
    const compiled = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
    const { view, chain, providerRequests } = await page(t, contractAddress, { chainId: 8453, artifact: compiled });
    chain.state.chain = '0x14a34';
    view.form = { kind: 'mint', amount: '100', recipient: '' };

    await view.reviewOperation();

    assert.equal(view.message, '');
    assert.equal(view.networkLabel, 'Base Mainnet');
    assert.equal(view.explorerUrl, 'https://basescan.org');
    assert.equal(view.connected, true);
    assert.equal(view.$refs.reviewDialog.open, true);
    assert.equal(view.reviewInfo.amount, '100 MX$');
    assert.doesNotMatch(view.reviewInfo.description, /de prueba/);
    const estimate = chain.walletCalls.find(call => call.method === 'eth_estimateGas');
    assert.equal(providerRequests.find(call => call.method === 'wallet_switchEthereumChain').params[0].chainId, '0x2105');
    assert.equal(estimate.params[0].to, contractAddress);
    assert.equal(chain.sends().length, 0);
    assert.notEqual(treasuryStorageKey(contractAddress, 8453), TREASURY_STORAGE_KEY);
    assert.equal(chain.shared.storage.getItem(TREASURY_STORAGE_KEY), null);
});

test('Mainnet retries a missing pinned block twice with identical request bytes before reviewing a transfer', async t => {
    const contractAddress = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';
    const compiled = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
    const { view, chain, handlers, rpcUrl, rpcRequests, retryDelays } = await page(t, contractAddress, {
        chainId: 8453, artifact: compiled, rpcRetryDelays: [250, 500],
    });
    let misses = 0;
    handlers[rpcUrl] = options => {
        const request = JSON.parse(options.body);
        if (request.method === 'eth_getCode' && misses++ < 2) {
            return response({ jsonrpc: '2.0', id: 1, error: { code: -32001, message: 'block not found: 0x10' } });
        }
    };
    view.form = { kind: 'transfer', amount: '100', recipient };

    await view.reviewOperation();

    assert.equal(view.message, '');
    assert.equal(view.$refs.reviewDialog.open, true);
    assert.equal(view.reviewInfo.amount, '100 MX$');
    assert.equal(view.reviewInfo.recipient, recipient);
    assert.deepEqual(retryDelays, [250, 500]);
    const retries = rpcRequests.filter(request => JSON.parse(request.body).method === 'eth_getCode').slice(0, 3);
    assert.equal(retries.length, 3);
    assert.equal(new Set(retries.map(request => request.body)).size, 1);
    assert.deepEqual(JSON.parse(retries[0].body).params, [contractAddress, '0x10']);
    assert.equal(chain.sends().length, 0);
    assert.equal(chain.session.record(), null);
});

test('Mainnet stops after three missing-block read attempts and preserves the form without signing', async t => {
    const contractAddress = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';
    const compiled = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
    const { view, chain, handlers, rpcUrl, rpcRequests, retryDelays } = await page(t, contractAddress, {
        chainId: 8453, artifact: compiled, rpcRetryDelays: [250, 500],
    });
    handlers[rpcUrl] = options => JSON.parse(options.body).method === 'eth_getCode'
        ? response({ error: { code: -32001, message: 'block not found: 0x10' } }) : undefined;
    view.form = { kind: 'transfer', amount: '100', recipient };

    await view.reviewOperation();

    assert.match(view.message, /Base Mainnet no pudo completar/);
    assert.equal(view.$refs.reviewDialog.open, false);
    assert.equal(view.$refs.messageDialog.open, true);
    assert.equal(view.busy, false);
    assert.deepEqual(view.form, { kind: 'transfer', amount: '100', recipient });
    assert.deepEqual(retryDelays, [250, 500]);
    assert.equal(rpcRequests.filter(request => JSON.parse(request.body).method === 'eth_getCode').length, 3);
    assert.equal(chain.sends().length, 0);
    assert.equal(chain.session.record(), null);
});

test('Mainnet serializes concurrent contract reads with a bounded cadence', async t => {
    const contractAddress = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';
    const compiled = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
    const { view, chain, handlers, rpcUrl, rpcRequests, readDelays } = await page(t, contractAddress, { chainId: 8453, artifact: compiled });
    let concurrent = 0;
    let maximum = 0;
    handlers[rpcUrl] = async () => {
        concurrent++;
        maximum = Math.max(maximum, concurrent);
        await new Promise(resolve => setImmediate(resolve));
        concurrent--;
    };
    view.form = { kind: 'transfer', amount: '100', recipient };

    await view.reviewOperation();

    assert.equal(view.message, '');
    assert.equal(maximum, 1);
    assert.equal(readDelays.length, rpcRequests.length - 1);
    assert.ok(readDelays.every(delay => delay === 200));
    assert.equal(chain.sends().length, 0);
});

test('Mainnet honors a short Retry-After and reuses the exact read body without signing', async t => {
    const contractAddress = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';
    const compiled = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
    const { view, chain, handlers, rpcUrl, rpcRequests, retryDelays } = await page(t, contractAddress, {
        chainId: 8453, artifact: compiled, rpcRetryDelays: [2000],
    });
    let limited = false;
    handlers[rpcUrl] = options => {
        if (JSON.parse(options.body).method !== 'eth_getCode' || limited) return;
        limited = true;
        return { ...response({}, 429), headers: { get: name => name === 'retry-after' ? '2' : null } };
    };
    view.form = { kind: 'transfer', amount: '100', recipient };

    await view.reviewOperation();

    assert.equal(view.message, '');
    assert.equal(view.$refs.reviewDialog.open, true);
    assert.deepEqual(retryDelays, [2000]);
    const attempts = rpcRequests.filter(request => JSON.parse(request.body).method === 'eth_getCode').slice(0, 2);
    assert.equal(attempts.length, 2);
    assert.equal(attempts[0].body, attempts[1].body);
    assert.equal(chain.sends().length, 0);
});

test('Mainnet rate-limit retries stop after three attempts and discard queued sibling reads', async t => {
    const contractAddress = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';
    const compiled = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
    const { view, chain, handlers, rpcUrl, rpcRequests, retryDelays } = await page(t, contractAddress, {
        chainId: 8453, artifact: compiled, rpcRetryDelays: [1000, 2000],
    });
    handlers[rpcUrl] = options => JSON.parse(options.body).method === 'eth_getCode' ? response({}, 429) : undefined;
    view.form = { kind: 'transfer', amount: '100', recipient };

    await view.reviewOperation();
    await new Promise(resolve => setImmediate(resolve));

    assert.match(view.message, /No se pudo consultar Base Mainnet/);
    assert.deepEqual(retryDelays, [1000, 2000]);
    assert.equal(rpcRequests.filter(request => JSON.parse(request.body).method === 'eth_getCode').length, 3);
    assert.equal(rpcRequests.filter(request => JSON.parse(request.body).method === 'eth_call').length, 0);
    assert.equal(chain.sends().length, 0);
    assert.equal(chain.session.record(), null);
    delete handlers[rpcUrl];
    await view.reviewOperation();
    assert.equal(view.$refs.reviewDialog.open, true);
});

test('Mainnet never retries earlier than a long Retry-After', async t => {
    const contractAddress = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';
    const compiled = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
    const { view, chain, handlers, rpcUrl, rpcRequests, retryDelays } = await page(t, contractAddress, { chainId: 8453, artifact: compiled });
    handlers[rpcUrl] = options => JSON.parse(options.body).method === 'eth_getCode'
        ? { ...response({}, 429), headers: { get: () => '60' } } : undefined;
    view.form = { kind: 'transfer', amount: '100', recipient };

    await view.reviewOperation();

    assert.match(view.message, /No se pudo consultar Base Mainnet/);
    assert.equal(rpcRequests.filter(request => JSON.parse(request.body).method === 'eth_getCode').length, 1);
    assert.deepEqual(retryDelays, []);
    assert.equal(chain.sends().length, 0);
});

for (const [title, failedResponse] of [
    ['other RPC error codes', () => response({ error: { code: -32000, message: 'block not found' } })],
    ['unrelated missing-resource errors', () => response({ error: { code: -32001, message: 'transaction not found' } })],
]) {
    test(`Mainnet does not retry ${title}`, async t => {
        const contractAddress = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';
        const compiled = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
        const { view, chain, handlers, rpcUrl, rpcRequests, retryDelays } = await page(t, contractAddress, { chainId: 8453, artifact: compiled });
        handlers[rpcUrl] = options => JSON.parse(options.body).method === 'eth_getCode' ? failedResponse() : undefined;
        view.form = { kind: 'transfer', amount: '100', recipient };

        await view.reviewOperation();

        assert.match(view.message, /Base Mainnet/);
        assert.equal(view.$refs.reviewDialog.open, false);
        assert.equal(rpcRequests.filter(request => JSON.parse(request.body).method === 'eth_getCode').length, 1);
        assert.deepEqual(retryDelays, []);
        assert.equal(chain.sends().length, 0);
    });
}

test('Sepolia retains its existing single-attempt missing-block behavior', async t => {
    const { view, chain, handlers, rpcUrl, rpcRequests, retryDelays } = await page(t);
    handlers[rpcUrl] = options => JSON.parse(options.body).method === 'eth_getCode'
        ? response({ error: { code: -32001, message: 'block not found: 0x10' } }) : undefined;
    view.form = { kind: 'transfer', amount: '100', recipient };

    await view.reviewOperation();

    assert.match(view.message, /Base Sepolia no pudo completar/);
    assert.equal(rpcRequests.filter(request => JSON.parse(request.body).method === 'eth_getCode').length, 1);
    assert.deepEqual(retryDelays, []);
    assert.equal(chain.sends().length, 0);
});

test('Mainnet never applies public-read retries to a wallet send with an uncertain result', async t => {
    const contractAddress = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';
    const compiled = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
    const { view, chain, retryDelays } = await page(t, contractAddress, { chainId: 8453, artifact: compiled });
    view.form = { kind: 'transfer', amount: '100', recipient };
    await view.reviewOperation();
    chain.state.sendError = Object.assign(new Error('block not found'), { code: -32001 });

    await view.sendOperation();

    assert.equal(chain.sends().length, 1);
    assert.equal(chain.session.record().state, 'signing');
    assert.deepEqual(retryDelays, []);
    assert.equal(view.$refs.messageDialog.open, true);
});

test('a changed server network clears stale balances and stops operations until reload', async t => {
    const { view, chain, data } = await page(t);
    data.network.chainId = 8453;

    await view.refresh();

    assert.match(view.message, /Recarga la página/);
    assert.equal(view.configured, false);
    assert.equal(view.connected, false);
    assert.equal(view.metrics.supply, '—');
    assert.equal(view.metrics.minted, '—');
    assert.deepEqual(view.history, []);
    assert.equal(chain.sends().length, 0);
});

test('a slow background refresh leaves MetaMask connection available and cannot apply its stale response afterward', async t => {
    const contractAddress = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';
    const compiled = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
    const { view, chain, handlers, providerRequests, data } = await page(t, contractAddress, { chainId: 8453, artifact: compiled });
    const started = Promise.withResolvers();
    const release = Promise.withResolvers();
    let signal;
    handlers[routes.show] = options => { signal = options.signal; started.resolve(); return release.promise; };
    const refresh = view.refresh(true);
    await started.promise;
    assert.equal(view.loading, false);
    assert.equal(view.refreshing, true);

    await view.connectWallet();

    assert.equal(providerRequests.filter(request => request.method === 'eth_requestAccounts').length, 1);
    assert.equal(view.connected, true);
    assert.equal(signal.aborted, true);
    assert.equal(view.refreshing, false);
    release.resolve(response({ ...data, network: { chainId: 84532, contractAddress: CONTRACT_ADDRESS } }));
    await refresh;
    assert.equal(view.configured, true);
    assert.equal(view.connected, true);
    assert.equal(view.metrics.supply, '1,000');
    assert.equal(view.$refs.messageDialog.open, false);
    assert.equal(chain.sends().length, 0);
});

test('background polling and focus events do not overlap an outstanding metrics request', async t => {
    const { view, handlers, window, timers, data } = await page(t);
    const release = Promise.withResolvers();
    let requests = 0;
    handlers[routes.show] = () => { requests++; return release.promise; };
    const refresh = view.refresh(true);
    await Promise.resolve();
    for (const callback of timers) { callback(); callback(); }
    window.dispatchEvent(new Event('focus'));
    await view.refresh(true);

    assert.equal(requests, 1);
    assert.equal(view.loading, false);
    assert.equal(view.refreshing, true);
    release.resolve(response(data));
    await refresh;
    assert.equal(view.refreshing, false);
});

test('checking a signing journal interrupts background loading without waiting for the server or resending', async t => {
    const { view, chain, handlers, data, providerRequests } = await page(t);
    chain.session.save({ id: 'pending-signature', kind: 'transfer', amount: '100000000', recipient, nonce: '0x1', state: 'signing' });
    view.updateRecord();
    const saved = chain.shared.storage.getItem(TREASURY_STORAGE_KEY);
    const release = Promise.withResolvers();
    let requests = 0;
    let signal;
    handlers[routes.show] = options => { requests++; signal = options.signal; return release.promise; };
    const refresh = view.refresh(true);
    await Promise.resolve();

    await view.checkOperation();

    assert.match(view.message, /Revisa MetaMask/);
    assert.equal(view.$refs.messageDialog.open, true);
    assert.equal(view.busy, false);
    assert.equal(view.refreshing, false);
    assert.equal(signal.aborted, true);
    assert.equal(requests, 1);
    assert.equal(providerRequests.length, 0);
    assert.equal(chain.sends().length, 0);
    assert.equal(chain.shared.storage.getItem(TREASURY_STORAGE_KEY), saved);
    release.resolve(response(data));
    await refresh;
    view.closeMessage();
    await view.reviewOperation();
    assert.match(view.message, /solicitud pendiente/);
    assert.equal(view.$refs.reviewDialog.open, false);
    assert.equal(chain.shared.storage.getItem(TREASURY_STORAGE_KEY), saved);
    assert.equal(chain.sends().length, 0);
});

test('explicit unsigned Mainnet recovery preserves the original transfer and opens a new review without sending', async t => {
    const contractAddress = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';
    const compiled = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
    const { view, chain, providerRequests } = await page(t, contractAddress, { chainId: 8453, artifact: compiled });
    chain.session.save({ id: 'unsigned-transfer', kind: 'transfer', amount: '100000000', recipient, nonce: '0x1', state: 'signing' });
    view.updateRecord();
    view.form = { kind: 'mint', amount: '999', recipient: '' };

    view.openUnsignedRecovery();

    assert.equal(view.$refs.unsignedRecoveryDialog.open, true);
    assert.equal(view.unsignedRecovery.amount, '100 MX$');
    assert.equal(view.unsignedRecovery.recipient, recipient);
    assert.equal(providerRequests.length, 0);
    assert.equal(chain.session.record().state, 'signing');

    await view.withdrawUnsignedTransfer();

    assert.equal(view.message, '');
    assert.equal(chain.session.record().state, 'withdrawn');
    assert.equal(view.canWithdrawUnsignedTransfer, false);
    assert.equal(view.$refs.unsignedRecoveryDialog.open, false);
    assert.equal(view.$refs.reviewDialog.open, true);
    assert.equal(view.reviewInfo.title, 'Distribuir MX$');
    assert.equal(view.reviewInfo.amount, '100 MX$');
    assert.equal(view.reviewInfo.recipient, recipient);
    assert.deepEqual(view.form, { kind: 'transfer', amount: '100', recipient });
    assert.equal(chain.sends().length, 0);
});

test('closing unsigned recovery or changing accounts preserves the signing journal and cannot prepare a replacement', async t => {
    const { view, chain, provider, providerRequests } = await page(t);
    chain.session.save({ id: 'unsigned-transfer', kind: 'transfer', amount: '100000000', recipient, nonce: '0x1', state: 'signing' });
    view.updateRecord();
    const saved = chain.shared.storage.getItem(TREASURY_STORAGE_KEY);
    view.openUnsignedRecovery();
    view.closeUnsignedRecovery();

    assert.equal(view.$refs.unsignedRecoveryDialog.open, false);
    assert.equal(view.unsignedRecovery, null);
    assert.equal(chain.shared.storage.getItem(TREASURY_STORAGE_KEY), saved);
    assert.equal(providerRequests.length, 0);

    await view.connectWallet();
    view.openUnsignedRecovery();
    provider.emit('accountsChanged', [recipient]);
    await view.withdrawUnsignedTransfer();

    assert.equal(view.$refs.unsignedRecoveryDialog.open, false);
    assert.equal(view.$refs.reviewDialog.open, false);
    assert.equal(chain.shared.storage.getItem(TREASURY_STORAGE_KEY), saved);
    assert.equal(chain.sends().length, 0);
});

test('a failed unsigned recovery keeps the journal and shows an error instead of opening a new financial review', async t => {
    const { view, chain } = await page(t);
    chain.session.save({ id: 'unsigned-transfer', kind: 'transfer', amount: '100000000', recipient, nonce: '0x1', state: 'signing' });
    view.updateRecord();
    const saved = chain.shared.storage.getItem(TREASURY_STORAGE_KEY);
    view.openUnsignedRecovery();
    chain.state.nonce = 2;

    await view.withdrawUnsignedTransfer();

    assert.notEqual(view.message, '');
    assert.equal(view.$refs.messageDialog.open, true);
    assert.equal(view.$refs.reviewDialog.open, false);
    assert.equal(chain.shared.storage.getItem(TREASURY_STORAGE_KEY), saved);
    assert.equal(view.canWithdrawUnsignedTransfer, true);
    assert.equal(chain.sends().length, 0);
});

test('a pending transaction with a hash offers status recovery without unsigned withdrawal', async t => {
    const { view, chain } = await page(t);
    chain.session.save({ id: 'submitted-transfer', kind: 'transfer', amount: '100000000', recipient, nonce: '0x1', state: 'pending', hash, walletHash: hash });
    view.updateRecord();

    view.openUnsignedRecovery();

    assert.equal(view.canWithdrawUnsignedTransfer, false);
    assert.equal(view.$refs.unsignedRecoveryDialog.open, false);
    assert.equal(chain.session.record().state, 'pending');
    assert.equal(chain.sends().length, 0);
});

test('completion of an aborted refresh cannot clear a newer refresh indicator', async t => {
    const { view, handlers, data } = await page(t);
    const first = Promise.withResolvers();
    const second = Promise.withResolvers();
    let requests = 0;
    handlers[routes.show] = () => ++requests === 1 ? first.promise : second.promise;
    const oldRefresh = view.refresh(true);
    await Promise.resolve();
    await view.connectWallet();
    const newRefresh = view.refresh(true);
    await Promise.resolve();
    first.resolve(response(data));
    await oldRefresh;

    assert.equal(view.refreshing, true);
    assert.equal(requests, 2);
    second.resolve(response(data));
    await newRefresh;
    assert.equal(view.refreshing, false);
});

test('initialization and an active manual action still block competing wallet requests', async t => {
    const { view, providerRequests } = await page(t);
    view.loading = true;
    await view.connectWallet();
    await view.reviewOperation();
    assert.equal(providerRequests.length, 0);
    view.loading = false;
    view.busy = true;
    await view.connectWallet();
    await view.checkOperation();
    assert.equal(providerRequests.length, 0);
    assert.equal(view.$refs.messageDialog.open, false);
    view.busy = false;
});

test('unsupported networks and mismatched RPC endpoints are rejected before initialization', () => {
    assert.throws(() => createMxDollarAdministration({ chainId: 1 }), /red configurada/);
    assert.throws(() => createMxDollarAdministration({ chainId: 8453, rpcUrl: 'https://sepolia.base.org' }), /RPC/);
});

test('the dashboard distinguishes treasury holdings, distributed tokens and historical supply without requesting a signature', async t => {
    const { view, chain } = await page(t);

    assert.deepEqual(view.metrics, { supply: '1,000', treasury: '500', distributed: '500', minted: '1,000', burned: '0', reserves: '1,000.00' });
    assert.equal(view.history[0].hash, hash);
    assert.equal(view.history[0].type, 'Transferencia');
    assert.equal(view.history[0].date, 'Bloque 16');
    assert.equal(view.$refs.reviewDialog.open, false);
    assert.equal(chain.walletCalls.length, 0);
});

test('reviewing a mint connects MetaMask and displays the requested amount without sending tokens', async t => {
    const { view, chain, provider } = await page(t);
    const request = provider.request;
    let connectionRequests = 0;
    provider.request = async input => {
        if (input.method === 'eth_requestAccounts') connectionRequests++;
        return request(input);
    };
    view.form = { kind: 'mint', amount: '100', recipient: '' };

    await view.reviewOperation();

    assert.equal(connectionRequests, 1);
    assert.equal(view.connected, true);
    assert.equal(view.$refs.reviewDialog.open, true);
    assert.equal(view.reviewInfo.title, 'Emitir a tesorería');
    assert.equal(view.reviewInfo.amount, '100 MX$');
    assert.equal(view.reviewInfo.recipient, ADMIN_ADDRESS);
    assert.equal(chain.sends().length, 0);
    assert.equal(chain.shared.storage.getItem(TREASURY_STORAGE_KEY), null);
});

test('rejecting the connection preserves the mint form and never opens a transaction review', async t => {
    const { view, chain, provider } = await page(t);
    const request = provider.request;
    provider.request = async input => {
        if (input.method === 'eth_requestAccounts') throw Object.assign(new Error('User rejected connection'), { code: 4001 });
        return request(input);
    };
    view.form = { kind: 'mint', amount: '100', recipient: '' };

    await view.reviewOperation();

    assert.equal(view.connected, false);
    assert.equal(view.busy, false);
    assert.equal(view.form.amount, '100');
    assert.equal(view.$refs.reviewDialog.open, false);
    assert.equal(view.$refs.messageDialog.open, true);
    assert.match(view.message, /cancelada en MetaMask/);
    assert.equal(chain.sends().length, 0);
});

test('review without a MetaMask provider explains how to continue in Edge and preserves the amount', async t => {
    const { view, chain, window } = await page(t);
    delete window.ethereum;
    view.form = { kind: 'mint', amount: '100', recipient: '' };

    await view.reviewOperation();

    assert.equal(view.connected, false);
    assert.equal(view.form.amount, '100');
    assert.equal(view.$refs.reviewDialog.open, false);
    assert.equal(view.$refs.messageDialog.open, true);
    assert.match(view.message, /Edge/);
    assert.equal(chain.walletCalls.length, 0);
});

test('connecting a different account cannot review or emit treasury tokens', async t => {
    const { view, chain } = await page(t);
    chain.state.account = recipient;
    view.form = { kind: 'mint', amount: '100', recipient: '' };

    await view.reviewOperation();

    assert.equal(view.connected, false);
    assert.equal(view.$refs.reviewDialog.open, false);
    assert.match(view.message, /cuenta administradora/);
    assert.equal(chain.sends().length, 0);
});

test('repeated review clicks during connection open one request and retain the original mint amount', async t => {
    const { view, chain, provider } = await page(t);
    const request = provider.request;
    let releaseConnection, announceConnection;
    const connection = new Promise(resolve => { releaseConnection = resolve; });
    const started = new Promise(resolve => { announceConnection = resolve; });
    let connectionRequests = 0;
    provider.request = async input => {
        if (input.method === 'eth_requestAccounts') {
            connectionRequests++;
            announceConnection();
            await connection;
        }
        return request(input);
    };
    view.form = { kind: 'mint', amount: '100', recipient: '' };
    const firstReview = view.reviewOperation();
    assert.equal(await Promise.race([started.then(() => true), firstReview.then(() => false)]), true);
    view.form.amount = '999';
    await view.reviewOperation();
    assert.equal(connectionRequests, 1);
    assert.equal(view.busy, true);
    releaseConnection();
    await firstReview;

    assert.equal(view.reviewInfo.amount, '100 MX$');
    assert.equal(view.$refs.reviewDialog.open, true);
    assert.equal(view.busy, false);
    assert.equal(chain.sends().length, 0);
});

test('sending requires a fresh review and only explicit confirmation submits the amount shown in the popup', async t => {
    const { view, chain } = await page(t);
    await view.connectWallet();
    assert.equal(view.connected, true);
    await view.sendOperation();
    assert.equal(view.$refs.messageDialog.open, true);
    assert.match(view.message, /Revisa nuevamente/);
    assert.equal(chain.sends().length, 0);
    view.closeMessage();

    view.form = { kind: 'transfer', amount: '25.000001', recipient };
    await view.reviewOperation();
    assert.equal(view.$refs.reviewDialog.open, true);
    assert.equal(view.reviewInfo.amount, '25.000001 MX$');
    assert.equal(view.reviewInfo.recipient, recipient);
    assert.equal(chain.sends().length, 0);
    view.form.amount = '300';
    await view.sendOperation();

    assert.equal(chain.sends().length, 1);
    const record = JSON.parse(chain.shared.storage.getItem(TREASURY_STORAGE_KEY));
    assert.equal(record.amount, '25000001');
    assert.equal(record.recipient, recipient);
    assert.equal(record.state, 'pending');
    assert.equal(view.$refs.reviewDialog.open, false);
    assert.equal(view.operationRecord.hash, hash);
});

test('switching from transfer to mint or pause ignores hidden recipient and amount fields', async t => {
    const { view, chain } = await page(t);
    await view.connectWallet();
    view.form = { kind: 'mint', amount: '25', recipient };
    await view.reviewOperation();
    assert.equal(view.$refs.reviewDialog.open, true);
    assert.equal(view.reviewInfo.amount, '25 MX$');
    assert.equal(view.reviewInfo.recipient, ADMIN_ADDRESS);
    view.closeReview();
    view.form = { kind: 'pause', amount: 'invalid prior amount', recipient };
    await view.reviewOperation();
    assert.equal(view.$refs.reviewDialog.open, true);
    assert.equal(view.reviewInfo.title, 'Pausar token');
    assert.equal(view.reviewInfo.amount, null);
    assert.equal(chain.sends().length, 0);
    view.closeReview();
    await view.sendOperation();
    assert.equal(chain.sends().length, 0);
});

for (const event of ['disconnect', 'accountsChanged', 'chainChanged']) {
    test(`${event} closes the review and requires reconnection before a signature`, async t => {
        const { view, chain, provider } = await page(t);
        await view.connectWallet();
        view.form = { kind: 'mint', amount: '1', recipient: '' };
        await view.reviewOperation();
        assert.equal(view.$refs.reviewDialog.open, true);

        provider.emit(event);
        assert.equal(view.connected, false);
        assert.equal(view.$refs.reviewDialog.open, false);
        assert.equal(view.reviewInfo, null);
        await view.sendOperation();
        assert.equal(chain.sends().length, 0);
        assert.match(view.message, /Revisa nuevamente/);
    });
}

test('a failed background refresh replaces stale onchain balances with unknown values and recovers silently', async t => {
    const { view, chain, handlers, data } = await page(t);
    handlers[routes.show] = () => { throw new TypeError('Connection interrupted'); };
    await view.refresh(true);

    assert.equal(view.metrics.supply, '—');
    assert.equal(view.metrics.treasury, '—');
    assert.equal(view.metrics.distributed, '—');
    assert.equal(view.chainStatus, 'Consulta de red no disponible');
    assert.equal(view.$refs.messageDialog.open, false);
    delete handlers[routes.show];
    data.chain.treasuryBalance = '0';
    data.chain.circulating = '1000';
    await view.refresh(true);

    assert.equal(view.metrics.treasury, '0');
    assert.equal(view.metrics.distributed, '1,000');
    assert.equal(view.$refs.messageDialog.open, false);
    assert.equal(chain.walletCalls.length, 0);
});

test('background refresh synchronizes a nearly current index and renders the full confirmed overview without signing', async t => {
    const { view, chain, data, handlers, posts } = await page(t);
    data.indexing = { configured: true, complete: false, nextBlock: 100, confirmedBlock: 102, issued: null, burned: null };
    handlers[routes.sync] = () => response({
        ...data,
        chain: { available: true, supply: '1125', treasuryBalance: '625', circulating: '500', paused: false, blockNumber: 102 },
        indexing: { configured: true, complete: true, nextBlock: 103, confirmedBlock: 102, issued: '1150', burned: '25' },
    });

    await view.refresh(true);

    assert.deepEqual(posts, [{ url: routes.sync, payload: {} }]);
    assert.deepEqual(view.metrics, { supply: '1,125', treasury: '625', distributed: '500', minted: '1,150', burned: '25', reserves: '1,000.00' });
    assert.equal(view.syncState.complete, true);
    assert.equal(view.customers[0].name, 'Denisse');
    assert.equal(view.history[0].hash, hash);
    assert.equal(view.$refs.messageDialog.open, false);
    assert.equal(chain.walletCalls.length, 0);
});

test('historical reserve and redemption records remain readable without creating or cancelling operations', async t => {
    const { view, posts, data, chain } = await page(t);
    data.reserve.entries = [{ id: 'reserve-1', type: 'deposit', amount: '125.50', reference: 'Archivo', actorName: 'Administrador' }];
    data.redemptions = [{ id: 'redemption-1', amount: '2.000001', customerName: 'Cliente', reference: 'Archivo', status: 'requested' }];
    await view.refresh();

    assert.equal(view.reserveEntries[0].amount, '125.50');
    assert.equal(view.redemptions[0].amount, '2.000001');
    assert.equal(view.redemptions[0].status, 'requested');
    assert.equal(view.saveReserve, undefined);
    assert.equal(view.createRedemption, undefined);
    assert.equal(view.cancelRedemption, undefined);
    assert.equal(posts.length, 0);
    assert.equal(chain.walletCalls.length, 0);
});

test('an undeployed MX$ contract shows unavailable metrics and never prompts the wallet', async t => {
    const { view, chain, providerRequests, posts } = await page(t, null);
    view.form.amount = '100';

    await view.reviewOperation();

    assert.equal(view.configured, false);
    assert.equal(view.metrics.supply, '—');
    assert.equal(view.metrics.treasury, '—');
    assert.equal(view.metrics.distributed, '—');
    assert.equal(view.metrics.minted, '—');
    assert.equal(view.metrics.burned, '—');
    assert.equal(view.history.length, 0);
    assert.equal(view.chainStatus, 'Despliegue de MX$ pendiente');
    assert.match(view.message, /despliega y configura/);
    assert.equal(view.$refs.reviewDialog.open, false);
    assert.equal(view.connected, false);
    assert.deepEqual(providerRequests, []);
    assert.deepEqual(posts, []);
    assert.equal(chain.walletCalls.length, 0);
    assert.equal(chain.shared.storage.getItem(TREASURY_STORAGE_KEY), null);
});

test('legacy MXNT history remains separate from current MX$ balances and filters without prompting the wallet', async t => {
    const { view, chain, providerRequests, posts, data } = await page(t);
    data.legacy = {
        symbol: 'MXNT', contractAddress: '0x467f85f4210b285f27a00f82a6d7d4f88770656d',
        issued: '1100', burned: '50',
        history: [{ id: 'legacy-event', type: 'mint', amount: '1100', blockNumber: 15 }],
    };

    await view.refresh();
    view.selectHistoryFilter('mint');

    assert.deepEqual(view.metrics, { supply: '1,000', treasury: '500', distributed: '500', minted: '1,000', burned: '0', reserves: '1,000.00' });
    assert.equal(view.legacy.symbol, 'MXNT');
    assert.equal(view.legacy.contractAddress, '0x467f85f4210b285f27a00f82a6d7d4f88770656d');
    assert.equal(view.legacy.issued, '1,100');
    assert.equal(view.legacy.burned, '50');
    assert.deepEqual(view.legacy.history, [{ id: 'legacy-event', type: 'mint', amount: '1,100', blockNumber: 15, typeLabel: 'Emisión' }]);
    assert.deepEqual(view.history.map(entry => entry.id), ['event-1']);
    assert.deepEqual(view.filteredHistory, []);
    assert.deepEqual(providerRequests, []);
    assert.deepEqual(posts, []);
    assert.equal(chain.walletCalls.length, 0);
    assert.equal(chain.shared.storage.getItem(TREASURY_STORAGE_KEY), null);
});
