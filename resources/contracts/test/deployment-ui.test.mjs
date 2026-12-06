import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { ADMIN_ADDRESS, CHAIN_ID, DEPLOYMENT_STORAGE_KEY } from '../web/deployment.mjs';
import { CONTRACT_ADDRESS } from './mx-dollar-fixture.mjs';

const artifact = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json', import.meta.url)));
const html = readFileSync(new URL('../web/index.html', import.meta.url), 'utf8');
const emptyConfig = { chainId: 84532, contractAddress: null, deploymentBlock: null };
const configured = { chainId: 84532, contractAddress: CONTRACT_ADDRESS, deploymentBlock: 16 };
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
    async click() {
        for (const listener of this.listeners.get('click') ?? []) await listener({ type: 'click' });
    }
}

async function page(t, { config = emptyConfig, configError = false, record = null } = {}) {
    const originals = new Map();
    const provide = (name, value) => {
        originals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    };
    t.after(() => {
        for (const [name, descriptor] of originals) {
            if (descriptor) Object.defineProperty(globalThis, name, descriptor);
            else delete globalThis[name];
        }
    });
    const elements = Object.fromEntries([...html.matchAll(/<[^>]*\bid="([^"]+)"[^>]*>/g)].map(([tag, id]) => [id,
        Object.assign(new Events(), { id, textContent: '', value: '', open: false, disabled: tag.includes(' disabled'), hidden: tag.includes(' hidden'),
            showModal() { this.open = true; }, close() { this.open = false; } })]));
    const stored = new Map(record ? [[DEPLOYMENT_STORAGE_KEY, JSON.stringify(record)]] : []);
    const walletCalls = [];
    const rpcCalls = [];
    const writes = [];
    const provider = { isMetaMask: true, request: async request => {
        walletCalls.push(request);
        switch (request.method) {
            case 'eth_accounts': case 'eth_requestAccounts': return [ADMIN_ADDRESS];
            case 'eth_chainId': return CHAIN_ID;
            case 'eth_estimateGas': return '0x10000';
            default: throw new Error(`Unexpected wallet request ${request.method}`);
        }
    } };
    provide('window', Object.assign(new Events(), { ethereum: provider }));
    provide('document', { querySelectorAll: () => Object.values(elements) });
    provide('navigator', { locks: { request: async (_name, _options, callback) => callback({}) } });
    provide('localStorage', { getItem: key => stored.get(key) ?? null,
        setItem: (key, value) => { writes.push({ key, value }); stored.set(key, value); }, removeItem: key => stored.delete(key) });
    provide('setTimeout', (callback, delay) => { if (delay === 150) queueMicrotask(callback); return 1; });
    provide('clearTimeout', () => {});
    provide('fetch', async (url, options) => {
        if (url === '/deployment-config.json') return { ok: !configError, json: async () => config };
        if (url === '/artifact.json') return { ok: true, json: async () => artifact };
        assert.equal(url, 'https://sepolia.base.org');
        const request = JSON.parse(options.body);
        rpcCalls.push(request);
        const responses = { eth_chainId: CHAIN_ID, eth_getBalance: '0x100000000000000', eth_getTransactionReceipt: null };
        assert.ok(Object.hasOwn(responses, request.method), `Unexpected RPC ${request.method}`);
        return { ok: true, json: async () => ({ jsonrpc: '2.0', id: request.id, result: responses[request.method] }) };
    });
    await import(`../web/app.mjs?ui-test=${++pageNumber}`);
    return { elements, walletCalls, rpcCalls, stored, writes };
}

test('without a configured contract the original connection and deployment review remain available', async t => {
    const { elements, walletCalls, writes } = await page(t);
    assert.equal(elements.connect.disabled, false);
    assert.equal(elements.review.disabled, true);
    assert.equal(elements.issuanceLink.hidden, true);
    await elements.connect.click();
    assert.equal(elements.review.disabled, false);
    await elements.review.click();
    assert.equal(elements.reviewDialog.open, true);
    assert.equal(elements.deploy.disabled, false);
    assert.equal(walletCalls.some(call => call.method === 'eth_sendTransaction'), false);
    assert.equal(writes.length, 0);
});

test('a fresh browser with a configured contract offers emission and cannot deploy a duplicate', async t => {
    const { elements, walletCalls, writes } = await page(t, { config: configured });
    assert.equal(elements.resultTitle.textContent, 'Contrato configurado');
    assert.equal(elements.contractAddress.textContent, CONTRACT_ADDRESS);
    assert.equal(elements.deploymentBlock.textContent, 'Bloque de despliegue: 16');
    assert.equal(elements.issuanceLink.hidden, false);
    assert.equal(elements.explorer.href, `https://sepolia.basescan.org/address/${CONTRACT_ADDRESS}`);
    for (const id of ['connect', 'review', 'deploy']) {
        assert.equal(elements[id].disabled, true);
        await elements[id].click();
        assert.match(elements.messageText.textContent, /ya tiene un contrato configurado/);
    }
    assert.equal(walletCalls.length, 0);
    assert.equal(writes.length, 0);
    assert.equal(elements.reviewDialog.open, false);
});

test('failure to load deployment configuration keeps all creation actions blocked', async t => {
    const { elements, walletCalls, writes } = await page(t, { configError: true });
    for (const id of ['connect', 'review', 'deploy']) {
        assert.equal(elements[id].disabled, true);
        await elements[id].click();
        assert.match(elements.messageText.textContent, /comprobar la configuración/);
    }
    assert.equal(walletCalls.length, 0);
    assert.equal(writes.length, 0);
});

test('configured deployment does not discard an unresolved journal or hide its recovery controls', async t => {
    const record = { state: 'signing', createdAt: '2026-12-02T12:00:00Z' };
    const { elements, stored, walletCalls } = await page(t, { config: configured, record });
    assert.equal(elements.recovery.hidden, false);
    assert.equal(elements.recover.disabled, false);
    assert.equal(elements.review.disabled, true);
    assert.deepEqual(JSON.parse(stored.get(DEPLOYMENT_STORAGE_KEY)), record);
    assert.equal(walletCalls.length, 0);
});
