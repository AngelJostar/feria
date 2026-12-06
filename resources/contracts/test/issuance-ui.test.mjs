import { CONTRACT_ADDRESS } from './mx-dollar-fixture.mjs';
const ISSUANCE_STORAGE_KEY = issuanceStorageKey(CONTRACT_ADDRESS);
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { ADMIN_ADDRESS, CHAIN_ID } from '../web/deployment.mjs';
import { contractReadData } from '../web/issuance-contract.mjs';
import { issuanceStorageKey } from '../web/issuance-session.mjs';
import { recipient, setup as treasurySetup } from './treasury-fixtures.mjs';

const artifact = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json', import.meta.url)));
const html = readFileSync(new URL('../web/issuance.html', import.meta.url), 'utf8');
const settle = () => new Promise(resolve => setImmediate(resolve));
let pageNumber = 0;

class Events {
    listeners = new Map();

    addEventListener(name, listener) {
        const listeners = this.listeners.get(name) ?? [];
        listeners.push(listener);
        this.listeners.set(name, listeners);
    }

    dispatchEvent(event) {
        for (const listener of this.listeners.get(event.type) ?? []) listener(event);
        return true;
    }
}

async function page(t, { storageEntries = [], walletRequest } = {}) {
    const originals = new Map();
    function provide(name, value) {
        originals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    t.after(() => {
        for (const [name, descriptor] of originals) {
            if (descriptor) Object.defineProperty(globalThis, name, descriptor);
            else delete globalThis[name];
        }
    });

    const elements = Object.fromEntries([...html.matchAll(/\bid="([^"]+)"/g)].map(([, id]) => {
        const element = new Events();
        Object.assign(element, {
            id, textContent: '', value: '', open: false,
            close() { this.open = false; },
            showModal() { this.open = true; },
        });
        return [id, element];
    }));
    const document = Object.assign(new Events(), { visibilityState: 'visible', querySelectorAll: () => Object.values(elements) });
    const walletCalls = [];
    const window = Object.assign(new Events(), {
        ethereum: { isMetaMask: true, request: async request => {
            walletCalls.push(request);
            if (walletRequest) return walletRequest(request);
            throw new Error('Unexpected wallet request');
        } },
    });
    const timers = [];
    const stored = new Map(storageEntries);
    const writes = [];
    const calls = [];
    const blocks = new Map();
    const chain = {
        balance: 1_000_000_000n, supply: 1_000_000_000n, admin: BigInt(ADMIN_ADDRESS),
        decimals: 6n, minter: 1n, paused: 0n, error: false,
    };
    let nextBlockGate;
    const reads = new Map(['admin', 'decimals', 'supply', 'balance', 'minter', 'paused'].map(kind => [contractReadData(kind), kind]));
    provide('document', document);
    provide('window', window);
    provide('navigator', { locks: { request: async (_name, _options, callback) => callback({}) } });
    provide('localStorage', {
        getItem: key => stored.get(key) ?? null,
        setItem: (key, value) => { writes.push({ key, value }); stored.set(key, value); },
    });
    provide('setInterval', (callback, delay) => { const timer = { callback, delay }; timers.push(timer); return timer; });
    provide('clearInterval', timer => { const index = timers.indexOf(timer); if (index !== -1) timers.splice(index, 1); });
    if (walletRequest) provide('setTimeout', (callback, delay) => {
        assert.equal(delay, 150, 'only the provider discovery delay is expected');
        queueMicrotask(callback);
        return 0;
    });
    provide('fetch', async (url, options) => {
        if (url === '/deployment-config.json') return { ok: true, json: async () => ({ chainId: 84532, contractAddress: CONTRACT_ADDRESS, deploymentBlock: 1 }) };
        if (url === '/artifact.json') return { ok: true, json: async () => artifact };
        assert.equal(url, 'https://sepolia.base.org');
        const request = JSON.parse(options.body);
        calls.push(request);
        if (chain.error) throw new Error('RPC unavailable');
        let result;
        switch (request.method) {
            case 'eth_chainId': result = CHAIN_ID; break;
            case 'eth_blockNumber': {
                result = `0x${(blocks.size + 1).toString(16)}`;
                blocks.set(result, { ...chain });
                const gate = nextBlockGate;
                nextBlockGate = undefined;
                if (gate) await gate;
                break;
            }
            case 'eth_getCode': result = artifact.deployedBytecode; break;
            case 'eth_getBalance': result = '0x18da6273c780f'; break;
            case 'eth_call': {
                const kind = reads.get(request.params[0].data);
                assert.ok(kind, 'automatic refresh only uses known read methods');
                const value = blocks.get(request.params[1])[kind];
                result = `0x${value.toString(16).padStart(64, '0')}`;
                break;
            }
            default: throw new Error(`Unexpected RPC method: ${request.method}`);
        }
        return { ok: true, json: async () => ({ jsonrpc: '2.0', id: request.id, result }) };
    });

    await import(`../web/issuance.mjs?ui-test=${++pageNumber}`);
    return {
        elements, chain, document, window, calls, walletCalls, writes,
        async tick() {
            const timer = timers.find(timer => timer.delay === 15_000);
            assert.ok(timer, 'the visible page periodically refreshes its balance');
            timer.callback();
            await settle();
        },
        async focus() { window.dispatchEvent({ type: 'focus' }); await settle(); },
        async visibility(value) {
            document.visibilityState = value;
            document.dispatchEvent({ type: 'visibilitychange' });
            await settle();
        },
        holdNextRead() {
            let release;
            nextBlockGate = new Promise(resolve => { release = resolve; });
            return async () => { release(); await settle(); };
        },
    };
}

test('external transfers refresh the displayed balance on the timer and window focus without changing supply', async t => {
    const app = await page(t);
    assert.equal(app.elements.tokenBalance.textContent, '1000');

    app.chain.balance = 500_000_000n;
    await app.tick();
    assert.equal(app.elements.tokenBalance.textContent, '500');
    assert.equal(app.elements.supply.textContent, 'MX$ · Suministro: 1000');

    app.chain.balance = 250_000_000n;
    await app.focus();
    assert.equal(app.elements.tokenBalance.textContent, '250');
    assert.deepEqual(app.walletCalls, []);
    assert.deepEqual(app.writes, []);
});

test('a failed automatic read clears the stale amount and recovers silently on the next read', async t => {
    const app = await page(t);
    app.chain.error = true;
    await app.tick();
    assert.equal(app.elements.tokenBalance.textContent, '—');
    assert.ok(!app.elements.supply.textContent.includes('1000'));
    assert.equal(app.elements.messageDialog.open, false);

    app.chain.error = false;
    app.chain.balance = 500_000_000n;
    await app.focus();
    assert.equal(app.elements.tokenBalance.textContent, '500');
    assert.equal(app.elements.messageDialog.open, false);
    assert.deepEqual(app.walletCalls, []);
    assert.deepEqual(app.writes, []);
});

test('hidden pages and an open review do not poll, then visibility resumes balance updates', async t => {
    const app = await page(t);
    await app.visibility('hidden');
    const before = app.calls.length;
    app.chain.balance = 500_000_000n;
    await app.tick();
    await app.focus();
    assert.equal(app.calls.length, before);

    await app.visibility('visible');
    assert.equal(app.elements.tokenBalance.textContent, '500');
    app.elements.reviewDialog.open = true;
    const duringReview = app.calls.length;
    app.chain.balance = 400_000_000n;
    await app.tick();
    await app.focus();
    assert.equal(app.calls.length, duringReview);
    assert.equal(app.elements.reviewDialog.open, true);
    app.elements.reviewDialog.close();
    await app.tick();
    assert.equal(app.elements.tokenBalance.textContent, '400');
});

test('overlapping wakeups do not duplicate a background read', async t => {
    const app = await page(t);
    const release = app.holdNextRead();
    const before = app.calls.filter(call => call.method === 'eth_blockNumber').length;
    await app.tick();
    await app.focus();
    await app.tick();
    assert.equal(app.calls.filter(call => call.method === 'eth_blockNumber').length, before + 1);
    await release();
    assert.deepEqual(app.walletCalls, []);
});

test('an older background result cannot overwrite a completed foreground refresh', async t => {
    const app = await page(t);
    const release = app.holdNextRead();
    await app.tick();
    app.chain.balance = 500_000_000n;
    app.window.dispatchEvent({ type: 'storage', key: ISSUANCE_STORAGE_KEY });
    await settle();
    assert.equal(app.elements.tokenBalance.textContent, '500');

    await release();
    assert.equal(app.elements.tokenBalance.textContent, '500');
    assert.deepEqual(app.walletCalls, []);
    assert.deepEqual(app.writes, []);
});

test('a withdrawn unsigned transfer survives reload and permits a new issuance review without requesting a signature', async t => {
    const treasury = treasurySetup();
    treasury.session.save({
        id: 'unsigned-transfer-ui', kind: 'transfer', amount: '100000000', recipient,
        nonce: '0x1', state: 'signing', createdAt: '2026-12-05T12:00:00.000Z',
    });
    const withdrawn = await treasury.session.withdrawUnsignedTransfer({ recordId: 'unsigned-transfer-ui', confirmedUnsigned: true });
    const app = await page(t, {
        storageEntries: [treasury.session.storageKey, withdrawn.withdrawal.archiveKey].map(key => [key, treasury.shared.storage.getItem(key)]),
        walletRequest: async request => {
            switch (request.method) {
                case 'eth_requestAccounts':
                case 'eth_accounts': return [ADMIN_ADDRESS];
                case 'eth_chainId': return CHAIN_ID;
                case 'eth_estimateGas': return '0x10000';
                default: throw new Error(`Unexpected wallet request: ${request.method}`);
            }
        },
    });
    assert.equal(app.elements.operation.hidden, false);
    assert.equal(app.elements.operationTitle.textContent, 'Solicitud retirada sin firma');
    assert.equal(app.elements.operationText.textContent, 'Distribuir 100 MX$');
    assert.equal(app.elements.transactionLink.hidden, true);
    assert.equal(app.elements.check.hidden, true);
    assert.equal(app.elements.recovery.hidden, true);

    app.elements.connect.dispatchEvent({ type: 'click' });
    await settle();
    assert.equal(app.elements.reviewMint.disabled, false);
    app.elements.amount.value = '25';
    app.elements.reviewMint.dispatchEvent({ type: 'click' });
    await settle();

    assert.equal(app.elements.reviewDialog.open, true);
    assert.equal(app.elements.reviewOperation.textContent, '25 MX$ de prueba');
    assert.equal(app.elements.messageDialog.open, false);
    assert.deepEqual(app.walletCalls.filter(call => !['eth_requestAccounts', 'eth_accounts', 'eth_chainId', 'eth_estimateGas'].includes(call.method)), []);
    assert.deepEqual(treasury.sends(), []);
    assert.deepEqual(app.writes, []);
});
