import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { createMainnetPage, createMainnetReadRpc } from '../web/mainnet-ui.mjs';
import { ADMIN_ADDRESS, PILOT_STORAGE_KEY } from '../web/mainnet-deployment.mjs';

const html = readFileSync(new URL('../web/mainnet.html', import.meta.url), 'utf8');
const contractAddress = '0x2222222222222222222222222222222222222222';
const hash = `0x${'ab'.repeat(32)}`;
const artifact = { contractName: 'MXDollar', sourceName: 'src/MXDollar.sol', bytecode: '0x6000', deployedBytecode: '0x6000',
    abi: [{ type: 'constructor', stateMutability: 'nonpayable', inputs: [{ name: 'initialAdmin', type: 'address' }] }],
    linkReferences: {}, deployedLinkReferences: {} };
const configuration = { chainId: 8453, network: 'base-mainnet', rpcUrl: 'https://mainnet.base.org', contractAddress: null,
    adminAddress: ADMIN_ADDRESS, treasuryAddress: ADMIN_ADDRESS, decimals: 6, initialMint: '1000', initialMintUnits: '1000000000' };

class Element extends EventTarget {
    constructor(id = '') { super(); this.id = id; this.value = ''; this.textContent = ''; this.hidden = false; this.disabled = false; this.open = false; }
    showModal() { this.open = true; }
    close() { this.open = false; }
}

async function setup(t, { settings = configuration, ethBalance = '0.01', previousRecord = null, corruptedRecord = false,
    readTimeoutMs = 60000, configResponse = null } = {}) {
    const ui = Object.fromEntries([...html.matchAll(/\bid="([^"]+)"/g)].map(([, id]) => [id, new Element(id)]));
    const pageDocument = { querySelectorAll: () => Object.values(ui) };
    const pageWindow = Object.assign(new EventTarget(), { isSecureContext: true });
    const calls = [], fetchCalls = [], walletCalls = [], locks = [];
    const storage = new Map();
    const model = { phase: 'deploy', contractAddress: null, deploymentBlock: null, supply: '0', treasuryBalance: '0', ethBalance,
        minter: false, paused: false, chain: '0x2105', account: ADMIN_ADDRESS, record: previousRecord, corruptedRecord,
        autoConfirm: false, refreshError: null, sendError: null, sendGate: null };
    const provider = Object.assign(new EventEmitter(), { isMetaMask: true,
        request: async request => {
            walletCalls.push(request);
            if (['eth_requestAccounts', 'eth_accounts'].includes(request.method)) return [model.account];
            if (request.method === 'eth_chainId') return model.chain;
            if (request.method === 'wallet_switchEthereumChain') { model.chain = request.params[0].chainId; return null; }
            if (request.method === 'eth_sendTransaction') {
                if (model.sendGate) await model.sendGate;
                if (model.sendError) throw model.sendError;
                return hash;
            }
            throw new Error(`Unexpected wallet method ${request.method}`);
        },
    });
    pageWindow.ethereum = provider;
    let session;
    class Session {
        constructor(options) { this.options = options; this.prepared = null; this.connected = false; this.state = null; session = this; }
        notify() { this.options.onChange({ state: this.state, connected: this.connected }); }
        async refresh() {
            calls.push('refresh');
            this.state = null;
            this.notify();
            if (model.refreshError) throw model.refreshError;
            assert.equal(await this.options.rpc('eth_chainId'), '0x2105');
            this.state = { phase: model.phase, contractAddress: model.contractAddress, deploymentBlock: model.deploymentBlock,
                supply: model.supply, treasuryBalance: model.treasuryBalance, ethBalance: model.ethBalance, minter: model.minter, paused: model.paused };
            this.notify();
            return this.state;
        }
        async connect() {
            calls.push('connect');
            const wallet = this.options.wallet();
            const accounts = await wallet.request({ method: 'eth_requestAccounts' });
            if (accounts[0] !== ADMIN_ADDRESS) throw new Error('Selecciona la cuenta administradora de tesorería.');
            if (await wallet.request({ method: 'eth_chainId' }) !== '0x2105') throw new Error('Selecciona Base Mainnet (8453) en MetaMask.');
            if (!this.onChange) {
                this.onChange = () => this.invalidate();
                for (const event of ['accountsChanged', 'chainChanged', 'disconnect']) wallet.on(event, this.onChange);
            }
            this.connected = true;
            this.notify();
            return this.refresh();
        }
        async switchNetwork() {
            this.invalidate();
            return this.options.wallet().request({ method: 'wallet_switchEthereumChain', params: [{ chainId: '0x2105' }] });
        }
        async review(kind) {
            calls.push(`review:${kind}`);
            if (!this.connected || kind !== model.phase || ['signing', 'pending'].includes(model.record?.state)) throw new Error('No puedes revisar este paso todavía.');
            this.prepared = Object.freeze({ kind, chainId: 8453, network: 'Base Mainnet', adminAddress: ADMIN_ADDRESS,
                contractAddress: model.contractAddress, amount: kind === 'mint' ? '1000' : null, needsFunding: model.ethBalance === '0', gasEstimate: null });
            return this.prepared;
        }
        async send() {
            if (!this.prepared) throw new Error('Revisa nuevamente la operación.');
            const prepared = this.prepared;
            this.prepared = null;
            calls.push(`send:${prepared.kind}`);
            return this.options.withLock(async () => {
                model.record = { kind: prepared.kind, state: 'signing' };
                this.options.onWalletWait(true);
                let transactionHash;
                try {
                    transactionHash = await this.options.wallet().request({ method: 'eth_sendTransaction', params: [{
                        from: ADMIN_ADDRESS, chainId: '0x2105', value: '0x0', kind: prepared.kind,
                        ...(prepared.kind === 'mint' ? { amount: '1000000000' } : {}),
                    }] });
                } finally { this.options.onWalletWait(false); }
                model.record = { ...model.record, state: 'pending', hash: transactionHash };
                return model.record;
            });
        }
        completeRecord() {
            model.record = { ...model.record, state: 'confirmed' };
            if (model.record.kind === 'deploy') Object.assign(model, { phase: 'grant', contractAddress, deploymentBlock: 10 });
            if (model.record.kind === 'grant') Object.assign(model, { phase: 'mint', minter: true });
            if (model.record.kind === 'mint') Object.assign(model, { phase: 'complete', supply: '1000', treasuryBalance: '1000' });
        }
        async check() {
            calls.push('check');
            if (model.autoConfirm && model.record?.state === 'pending') this.completeRecord();
            return model.record;
        }
        async recover(transactionHash) {
            calls.push(`recover:${transactionHash}`);
            assert.equal(transactionHash, hash);
            model.record.hash = transactionHash;
            this.completeRecord();
            return model.record;
        }
        record() {
            if (model.corruptedRecord) throw new Error('No se pudo leer la operación anterior. Revisa MetaMask.');
            return model.record;
        }
        invalidate() { this.connected = false; this.state = null; this.prepared = null; this.notify(); }
        destroy() {
            for (const event of ['accountsChanged', 'chainChanged', 'disconnect']) if (this.onChange) provider.removeListener(event, this.onChange);
            this.invalidate();
        }
    }
    const fetcher = async (url, options) => {
        fetchCalls.push({ url, options });
        if (url === '/mainnet-config.json') return configResponse ? configResponse() : { ok: true, json: async () => settings };
        if (url === '/mainnet-artifact.json') return { ok: true, json: async () => artifact };
        assert.equal(url, 'https://mainnet.base.org');
        assert.equal(JSON.parse(options.body).method, 'eth_chainId');
        return { ok: true, json: async () => ({ jsonrpc: '2.0', id: 1, result: '0x2105' }) };
    };
    const page = createMainnetPage({ document: pageDocument, window: pageWindow, storage, fetch: fetcher, Session, readTimeoutMs,
        navigator: { locks: { request: async (key, options, action) => { locks.push({ key, options }); return action({}); } } } });
    t.after(() => page.destroy());
    await page.init();
    return { page, ui, model, session, provider, pageWindow, calls, walletCalls, fetchCalls, locks };
}

test('opening Mainnet reads public state without connecting or signing and never calls Sepolia', async t => {
    const { ui, walletCalls, fetchCalls, calls } = await setup(t);

    assert.deepEqual(walletCalls, []);
    assert.deepEqual(calls, ['refresh']);
    assert.deepEqual(fetchCalls.map(call => call.url), ['/mainnet-config.json', '/mainnet-artifact.json', 'https://mainnet.base.org']);
    assert.equal(ui.ethBalance.textContent, '0.01');
    assert.equal(ui.supply.textContent, '—');
    assert.equal(ui.treasuryBalance.textContent, '—');
    assert.equal(ui.reviewDeploy.disabled, true);
    assert.equal(ui.reviewGrant.disabled, true);
    assert.equal(ui.reviewMint.disabled, true);
});

test('Sepolia configuration is rejected before any wallet interaction', async t => {
    const { ui, walletCalls, calls } = await setup(t, { settings: { ...configuration, chainId: 84532 } });

    assert.equal(ui.connect.disabled, true);
    assert.equal(ui.messageDialog.open, true);
    assert.match(ui.messageText.textContent, /Base Mainnet/);
    assert.deepEqual(walletCalls, []);
    assert.deepEqual(calls, []);
});

test('deployment review shows the exact treasury, zero supply and Mainnet without sending', async t => {
    const { page, ui, calls, walletCalls } = await setup(t);
    await page.connect();

    await page.review('deploy');

    assert.equal(ui.reviewDialog.open, true);
    assert.equal(ui.reviewOperation.textContent, 'Crear contrato MX$');
    assert.equal(ui.reviewTreasury.textContent, ADMIN_ADDRESS);
    assert.equal(ui.reviewAmount.textContent, '0 MX$');
    assert.equal(ui.reviewContract.textContent, 'Nuevo contrato · Dirección por confirmar');
    assert.equal(ui.confirm.disabled, false);
    assert.equal(calls.includes('send:deploy'), false);
    assert.equal(walletCalls.some(call => call.method === 'eth_sendTransaction'), false);
});

test('zero ETH still allows review but disables confirmation without inventing a fee', async t => {
    const { page, ui, calls } = await setup(t, { ethBalance: '0' });
    await page.connect();

    await page.review('deploy');

    assert.equal(ui.reviewDialog.open, true);
    assert.equal(ui.reviewFunding.hidden, false);
    assert.equal(ui.confirm.disabled, true);
    assert.equal(ui.ethBalance.textContent, '0');
    await page.confirm();
    assert.equal(calls.includes('send:deploy'), false);
});

test('only separate confirmed deployment, grant and initial mint complete the 1000 MX$ sequence', async t => {
    const { page, ui, model, calls, walletCalls, locks } = await setup(t);
    model.autoConfirm = true;
    await page.connect();
    assert.equal(ui.reviewDeploy.disabled, false);
    assert.equal(ui.reviewGrant.disabled, true);
    await page.review('deploy');
    await page.confirm();
    assert.equal(ui.reviewDeploy.disabled, true);
    assert.equal(ui.reviewGrant.disabled, false);
    assert.equal(ui.reviewMint.disabled, true);
    assert.equal(ui.supply.textContent, '0');
    assert.equal(ui.contractExplorer.href, `https://basescan.org/address/${contractAddress}`);
    await page.review('grant');
    assert.equal(ui.reviewAmount.textContent, '0 MX$');
    assert.equal(ui.reviewContract.textContent, contractAddress);
    await page.confirm();
    assert.equal(ui.reviewGrant.disabled, true);
    assert.equal(ui.reviewMint.disabled, false);
    await page.review('mint');
    assert.equal(ui.reviewAmount.textContent, '1,000 MX$ a tesorería');

    await page.confirm();

    assert.equal(ui.supply.textContent, '1000');
    assert.equal(ui.treasuryBalance.textContent, '1000');
    assert.equal(ui.mintStatus.textContent, 'Completada');
    assert.equal(ui.reviewMint.disabled, true);
    assert.deepEqual(calls.filter(call => call.startsWith('send:')), ['send:deploy', 'send:grant', 'send:mint']);
    assert.equal(walletCalls.filter(call => call.method === 'eth_sendTransaction').length, 3);
    assert.equal(walletCalls.findLast(call => call.method === 'eth_sendTransaction').params[0].amount, '1000000000');
    assert.ok(locks.every(lock => lock.key === 'feria.mx-dollar.mainnet.8453.pilot' && lock.options.ifAvailable === true));
});

test('confirm without a review cannot request a transaction', async t => {
    const { page, ui, walletCalls } = await setup(t);
    await page.connect();

    await page.confirm();

    assert.match(ui.messageText.textContent, /Revisa nuevamente/);
    assert.equal(walletCalls.some(call => call.method === 'eth_sendTransaction'), false);
});

test('a preexisting mint blocks the initial issuance without claiming that this page emitted 1000 MX$', async t => {
    const { page, ui, model, walletCalls } = await setup(t);
    Object.assign(model, { phase: 'complete', contractAddress, deploymentBlock: 10, supply: '50', treasuryBalance: '50', minter: true });

    await page.refresh();

    assert.equal(ui.connectionStatus.textContent, 'Emisión previa detectada');
    assert.equal(ui.mintStatus.textContent, 'Ya existe emisión');
    assert.equal(ui.reviewMint.disabled, true);
    assert.equal(ui.supply.textContent, '50');
    assert.deepEqual(walletCalls, []);
});

for (const close of ['cancelReview', 'escape']) {
    test(`${close} discards the prepared operation before any wallet signature`, async t => {
        const { page, ui, session, walletCalls } = await setup(t);
        await page.connect();
        await page.review('deploy');

        if (close === 'escape') ui.reviewDialog.dispatchEvent(new Event('cancel'));
        else ui.cancelReview.dispatchEvent(new Event('click'));
        await page.confirm();

        assert.equal(session.prepared, null);
        assert.equal(ui.reviewDialog.open, false);
        assert.equal(walletCalls.some(call => call.method === 'eth_sendTransaction'), false);
    });
}

for (const event of ['accountsChanged', 'chainChanged', 'disconnect']) {
    test(`${event} closes a Mainnet review and requires reconnection before signing`, async t => {
        const { page, ui, provider, walletCalls } = await setup(t);
        await page.connect();
        await page.review('deploy');

        provider.emit(event);
        await page.confirm();

        assert.equal(ui.reviewDialog.open, false);
        assert.equal(ui.confirm.disabled, true);
        assert.equal(ui.ethBalance.textContent, '—');
        assert.equal(walletCalls.some(call => call.method === 'eth_sendTransaction'), false);
    });
}

test('a wrong wallet network requires an explicit switch to 8453', async t => {
    const { page, ui, model, walletCalls } = await setup(t);
    model.chain = '0x14a34';

    await page.connect();

    assert.match(ui.messageText.textContent, /Base Mainnet/);
    assert.equal(walletCalls.some(call => call.method === 'wallet_switchEthereumChain'), false);
    assert.equal(ui.switchNetwork.hidden, false);
    await page.switchNetwork();
    assert.deepEqual(walletCalls.find(call => call.method === 'wallet_switchEthereumChain').params, [{ chainId: '0x2105' }]);
});

test('a pending journal offers read-only confirmation and blocks new reviews', async t => {
    const { page, ui, model, walletCalls } = await setup(t, { previousRecord: { kind: 'deploy', state: 'pending', hash } });
    assert.equal(ui.operationPanel.hidden, false);
    assert.equal(ui.check.hidden, false);
    assert.equal(ui.transactionExplorer.href, `https://basescan.org/tx/${hash}`);
    assert.equal(ui.reviewDeploy.disabled, true);
    model.autoConfirm = true;

    await page.check();

    assert.equal(ui.operationTitle.textContent, 'Operación confirmada');
    assert.equal(ui.contractAddress.textContent, contractAddress);
    assert.deepEqual(walletCalls, []);
});

test('an unknown wallet outcome exposes recovery without sending the operation again', async t => {
    const { page, ui, model, walletCalls } = await setup(t);
    await page.connect();
    await page.review('deploy');
    model.sendError = new Error('No se pudo obtener el resultado de MetaMask.');
    await page.confirm();
    assert.equal(ui.recovery.hidden, false);
    assert.equal(ui.reviewDeploy.disabled, true);
    ui.recoveryHash.value = hash;

    await page.recover();

    assert.equal(ui.operationTitle.textContent, 'Operación confirmada');
    assert.equal(ui.contractAddress.textContent, contractAddress);
    assert.equal(walletCalls.filter(call => call.method === 'eth_sendTransaction').length, 1);
});

test('a corrupted journal cannot enable another deployment', async t => {
    const { ui, walletCalls } = await setup(t, { corruptedRecord: true });

    assert.equal(ui.connect.disabled, true);
    assert.equal(ui.reviewDeploy.disabled, true);
    assert.equal(ui.messageDialog.open, true);
    assert.match(ui.messageText.textContent, /operación anterior/);
    assert.deepEqual(walletCalls, []);
});

test('a failed refresh hides stale balances and displays a closable error', async t => {
    const { page, ui, model } = await setup(t);
    await page.connect();
    model.refreshError = new Error('No se pudo consultar Base Mainnet.');

    await page.refresh();

    assert.equal(ui.ethBalance.textContent, '—');
    assert.equal(ui.supply.textContent, '—');
    assert.equal(ui.messageDialog.open, true);
    ui.closeMessage.dispatchEvent(new Event('click'));
    assert.equal(ui.messageDialog.open, false);
});

test('duplicate confirmation clicks produce only one wallet request', async t => {
    const { page, model, walletCalls } = await setup(t);
    await page.connect();
    await page.review('deploy');
    let finish;
    model.sendGate = new Promise(resolve => { finish = resolve; });

    const first = page.confirm();
    const second = page.confirm();
    finish();
    await Promise.all([first, second]);

    assert.equal(walletCalls.filter(call => call.method === 'eth_sendTransaction').length, 1);
});

test('Mainnet journal changes invalidate a review while Sepolia storage changes are ignored', async t => {
    const { page, ui, pageWindow, walletCalls } = await setup(t);
    await page.connect();
    await page.review('deploy');
    const sepolia = new Event('storage');
    sepolia.key = 'feria.mx-dollar.deployment.0x14a34';
    pageWindow.dispatchEvent(sepolia);
    assert.equal(ui.reviewDialog.open, true);

    const mainnet = new Event('storage');
    mainnet.key = PILOT_STORAGE_KEY;
    pageWindow.dispatchEvent(mainnet);
    await page.confirm();

    assert.equal(ui.reviewDialog.open, false);
    assert.equal(walletCalls.some(call => call.method === 'eth_sendTransaction'), false);
});

test('the real Mainnet session and compiled artifact produce an unfunded review without a signing request', async t => {
    const compiled = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
    const ui = Object.fromEntries([...html.matchAll(/\bid="([^"]+)"/g)].map(([, id]) => [id, new Element(id)]));
    const walletCalls = [], writes = [];
    const provider = Object.assign(new EventEmitter(), { isMetaMask: true, request: async request => {
        walletCalls.push(request);
        if (['eth_requestAccounts', 'eth_accounts'].includes(request.method)) return [ADMIN_ADDRESS];
        if (request.method === 'eth_chainId') return '0x2105';
        throw new Error(`Unexpected wallet request ${request.method}`);
    } });
    const page = createMainnetPage({
        document: { querySelectorAll: () => Object.values(ui) },
        window: Object.assign(new EventTarget(), { isSecureContext: true, ethereum: provider }),
        navigator: { locks: { request: () => { throw new Error('No lock needed before signing'); } } },
        storage: { getItem: () => null, setItem: (...args) => writes.push(args) },
        fetch: async (url, options) => {
            if (url === '/mainnet-config.json') return { ok: true, json: async () => configuration };
            if (url === '/mainnet-artifact.json') return { ok: true, json: async () => compiled };
            assert.equal(url, 'https://mainnet.base.org');
            const { method } = JSON.parse(options.body);
            const results = { eth_chainId: '0x2105', eth_blockNumber: '0x10', eth_getBalance: '0x0' };
            assert.ok(Object.hasOwn(results, method), `Unexpected RPC request ${method}`);
            return { ok: true, json: async () => ({ jsonrpc: '2.0', id: 1, result: results[method] }) };
        },
    });
    t.after(() => page.destroy());
    await page.init();
    assert.deepEqual(walletCalls, []);

    await page.connect();
    await page.review('deploy');

    assert.equal(ui.messageDialog.open, false);
    assert.equal(ui.reviewDialog.open, true);
    assert.equal(ui.reviewFunding.hidden, false);
    assert.equal(ui.confirm.disabled, true);
    assert.equal(ui.reviewTreasury.textContent, ADMIN_ADDRESS);
    assert.equal(ui.reviewAmount.textContent, '0 MX$');
    assert.deepEqual(writes, []);
    assert.ok(walletCalls.every(call => ['eth_requestAccounts', 'eth_accounts', 'eth_chainId'].includes(call.method)));
});

test('a transient missing block retries twice with the exact same read and block', async () => {
    const requests = [], waits = [], warnings = [];
    const rpc = createMainnetReadRpc({
        fetch: async (url, options) => {
            requests.push({ url, body: options.body });
            const data = requests.length < 3 ? { error: { code: -32001, message: 'block not found: 0x10' } } : { result: '0x0' };
            return { ok: true, json: async () => data };
        },
        wait: async milliseconds => waits.push(milliseconds),
        warn: (...args) => warnings.push(args),
    });

    assert.equal(await rpc('eth_getBalance', [ADMIN_ADDRESS, '0x10']), '0x0');

    assert.equal(requests.length, 3);
    assert.ok(requests.every(request => request.url === 'https://mainnet.base.org' && request.body === requests[0].body));
    assert.deepEqual(JSON.parse(requests[0].body).params, [ADMIN_ADDRESS, '0x10']);
    assert.deepEqual(waits, [250, 500]);
    assert.equal(warnings.length, 2);
});

test('a persistent missing block stops after two retries without changing the request', async () => {
    const requests = [], waits = [];
    const rpc = createMainnetReadRpc({
        fetch: async (_, options) => {
            requests.push(options.body);
            return { ok: true, json: async () => ({ error: { code: -32001, message: 'block not found: 0x10' } }) };
        },
        wait: async milliseconds => waits.push(milliseconds), warn: () => {},
    });

    await assert.rejects(rpc('eth_getBalance', [ADMIN_ADDRESS, '0x10']), /respuesta incompleta/);

    assert.equal(requests.length, 3);
    assert.equal(new Set(requests).size, 1);
    assert.deepEqual(waits, [250, 500]);
});

for (const failure of [
    { name: 'another RPC code', response: { ok: true, json: async () => ({ error: { code: -32000, message: 'block not found' } }) } },
    { name: 'another RPC message', response: { ok: true, json: async () => ({ error: { code: -32001, message: 'execution reverted' } }) } },
    { name: 'HTTP 503', response: { ok: false, status: 503 } },
    { name: 'HTTP 429', response: { ok: false, status: 429 } },
    { name: 'a malformed response', response: { ok: true, json: async () => ({ jsonrpc: '2.0' }) } },
]) {
    test(`${failure.name} is not retried as a missing-block error`, async () => {
        let calls = 0;
        const waits = [], warnings = [];
        const rpc = createMainnetReadRpc({ fetch: async () => { calls++; return failure.response; },
            wait: async milliseconds => waits.push(milliseconds), warn: (...args) => warnings.push(args) });

        await assert.rejects(rpc('eth_getBalance', [ADMIN_ADDRESS, '0x10']));

        assert.equal(calls, 1);
        assert.deepEqual(waits, []);
        if (!failure.response.ok) {
            assert.deepEqual(warnings, [['MX$ Mainnet: lectura HTTP rechazada', { method: 'eth_getBalance', status: failure.response.status }]]);
        }
    });
}

test('read diagnostics omit request parameters and redact long hexadecimal data', async () => {
    const warnings = [];
    const rpc = createMainnetReadRpc({
        fetch: async () => ({ ok: true, json: async () => ({ error: {
            code: -32000, message: `invalid ${ADMIN_ADDRESS}\n0x${'ab'.repeat(80)} ${'details '.repeat(40)}`,
        } }) }),
        warn: (...args) => warnings.push(args),
    });

    await assert.rejects(rpc('eth_getBalance', [ADMIN_ADDRESS, '0x10']));

    assert.equal(warnings.length, 1);
    assert.deepEqual(Object.keys(warnings[0][1]), ['method', 'code', 'message']);
    assert.equal(warnings[0][1].method, 'eth_getBalance');
    assert.equal(warnings[0][1].code, -32000);
    assert.equal(warnings[0][1].message.length, 160);
    assert.doesNotMatch(JSON.stringify(warnings), /0x[0-9a-f]{40,}/i);
    assert.doesNotMatch(warnings[0][1].message, /[\r\n\t]/);
});

test('wallet and transaction methods never enter the public read retry path', async () => {
    let calls = 0;
    const rpc = createMainnetReadRpc({ fetch: async () => { calls++; }, wait: async () => { throw new Error('Unexpected retry'); } });

    for (const method of ['eth_requestAccounts', 'eth_sendTransaction', 'eth_sendRawTransaction', 'wallet_switchEthereumChain', 'personal_sign']) {
        await assert.rejects(rpc(method, []), /solo admite consultas/);
    }

    assert.equal(calls, 0);
});

test('a wallet missing-block error is not retried and preserves its recovery journal', async t => {
    const { page, model, ui, walletCalls } = await setup(t);
    await page.connect();
    await page.review('deploy');
    model.sendError = Object.assign(new Error('block not found: 0x10'), { code: -32001 });

    await page.confirm();

    assert.equal(walletCalls.filter(call => call.method === 'eth_sendTransaction').length, 1);
    assert.equal(model.record.state, 'signing');
    assert.equal(ui.messageDialog.open, true);
    assert.equal(ui.reviewDeploy.disabled, true);
    assert.equal(ui.recovery.hidden, false);
});

test('exhausted missing-block retries clear real-session balances and open a closable popup', async t => {
    const compiled = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
    const ui = Object.fromEntries([...html.matchAll(/\bid="([^"]+)"/g)].map(([, id]) => [id, new Element(id)]));
    const requests = [], warnings = [];
    let fail = false;
    t.mock.method(console, 'warn', (...args) => warnings.push(args));
    const page = createMainnetPage({
        document: { querySelectorAll: () => Object.values(ui) }, window: new EventTarget(), navigator: {},
        storage: { getItem: () => null, setItem: () => { throw new Error('Unexpected journal write'); } },
        fetch: async (url, options) => {
            if (url === '/mainnet-config.json') return { ok: true, json: async () => configuration };
            if (url === '/mainnet-artifact.json') return { ok: true, json: async () => compiled };
            const request = JSON.parse(options.body);
            requests.push(request);
            if (fail && request.method === 'eth_getBalance') return { ok: true, json: async () => ({
                error: { code: -32001, message: 'block not found: 0x10' },
            }) };
            const results = { eth_chainId: '0x2105', eth_blockNumber: '0x10', eth_getBalance: '0x0' };
            assert.ok(Object.hasOwn(results, request.method), `Unexpected RPC request ${request.method}`);
            return { ok: true, json: async () => ({ result: results[request.method] }) };
        },
    });
    t.after(() => page.destroy());
    await page.init();
    assert.equal(ui.ethBalance.textContent, '0');
    requests.length = 0;
    fail = true;

    await page.refresh();

    assert.equal(requests.filter(request => request.method === 'eth_blockNumber').length, 1);
    const balances = requests.filter(request => request.method === 'eth_getBalance');
    assert.equal(balances.length, 3);
    assert.ok(balances.every(request => request.params[1] === '0x10'));
    assert.equal(warnings.length, 3);
    assert.equal(ui.ethBalance.textContent, '—');
    assert.equal(ui.supply.textContent, '—');
    assert.equal(ui.reviewDeploy.disabled, true);
    assert.equal(ui.messageDialog.open, true);
    assert.match(ui.messageText.textContent, /respuesta incompleta/);
    ui.closeMessage.dispatchEvent(new Event('click'));
    assert.equal(ui.messageDialog.open, false);
});

const historyFilter = { address: contractAddress, fromBlock: '0x10', toBlock: '0xd7', topics: [`0x${'cd'.repeat(32)}`, `0x${'0'.repeat(64)}`] };

function historyFixture({ historyChain = '0x2105', logs = [], primaryBlock = { number: '0xd7', hash },
    historyBlock = { number: '0xd7', hash }, failureAt = null } = {}) {
    const requests = [], warnings = [];
    const rpc = createMainnetReadRpc({
        fetch: async (url, options) => {
            const request = JSON.parse(options.body);
            const provider = url === 'https://mainnet.base.org' ? 'primary' : 'history';
            assert.ok(['https://mainnet.base.org', 'https://base-rpc.publicnode.com'].includes(url));
            requests.push({ provider, ...request });
            if (`${provider}:${request.method}` === failureAt) return { ok: false, status: 429 };
            let result;
            if (request.method === 'eth_chainId') result = historyChain;
            else if (request.method === 'eth_getLogs') result = logs;
            else if (request.method === 'eth_getBlockByNumber') result = provider === 'primary' ? primaryBlock : historyBlock;
            else throw new Error(`Unexpected RPC method ${request.method}`);
            return { ok: true, json: async () => ({ jsonrpc: '2.0', id: 1, result }) };
        },
        wait: async () => { throw new Error('Unexpected retry'); },
        warn: (...args) => warnings.push(args),
    });
    return { rpc, requests, warnings };
}

test('only logs use the history provider and return unchanged after both providers confirm the end block', async () => {
    const logs = [{ address: contractAddress, data: '0x01' }];
    const { rpc, requests } = historyFixture({ logs });
    const original = [structuredClone(historyFilter)];
    const result = await rpc('eth_getLogs', original);

    assert.equal(result, logs);
    assert.deepEqual(original, [historyFilter]);
    assert.deepEqual(requests.map(request => `${request.provider}:${request.method}`), [
        'history:eth_chainId', 'history:eth_getLogs', 'primary:eth_getBlockByNumber', 'history:eth_getBlockByNumber',
    ]);
    assert.deepEqual(requests[1].params, [historyFilter]);
    assert.deepEqual(requests[2].params, ['0xd7', false]);
    assert.deepEqual(requests[3].params, ['0xd7', false]);
});

test('identity, balances, transaction receipts and other public reads stay on the primary provider', async () => {
    const requests = [];
    const rpc = createMainnetReadRpc({ fetch: async (url, options) => {
        requests.push({ url, ...JSON.parse(options.body) });
        return { ok: true, json: async () => ({ result: '0x0' }) };
    } });
    const methods = ['eth_chainId', 'eth_getBalance', 'eth_blockNumber', 'eth_getCode', 'eth_call', 'eth_getTransactionCount',
        'eth_getTransactionByHash', 'eth_getTransactionReceipt', 'eth_getBlockByNumber', 'eth_estimateGas', 'eth_gasPrice', 'eth_maxPriorityFeePerGas'];

    for (const method of methods) await rpc(method, []);

    assert.equal(requests.length, methods.length);
    assert.ok(requests.every(request => request.url === 'https://mainnet.base.org'));
});

test('a wrong history chain fails before requesting any logs', async () => {
    const { rpc, requests } = historyFixture({ historyChain: '0x14a34' });

    await assert.rejects(rpc('eth_getLogs', [historyFilter]), /no corresponde a Base Mainnet/);

    assert.deepEqual(requests.map(request => request.method), ['eth_chainId']);
});

test('history queries reject missing, moving, malformed or inverted ranges before any network call', async () => {
    const { rpc, requests } = historyFixture();
    for (const params of [[], [{ ...historyFilter, fromBlock: undefined }], [{ ...historyFilter, toBlock: 'latest' }],
        [{ ...historyFilter, toBlock: '0xd7\n' }], [{ ...historyFilter, fromBlock: '0xd8' }], [{ ...historyFilter, blockHash: hash }]]) {
        await assert.rejects(rpc('eth_getLogs', params), /rango de bloques explícito/);
    }

    assert.deepEqual(requests, []);
});

for (const invalid of [
    { name: 'missing primary block', options: { primaryBlock: null } },
    { name: 'missing history block', options: { historyBlock: null } },
    { name: 'missing block hash', options: { historyBlock: { number: '0xd7' } } },
    { name: 'zero block hash', options: { historyBlock: { number: '0xd7', hash: `0x${'0'.repeat(64)}` } } },
    { name: 'different block hashes', options: { historyBlock: { number: '0xd7', hash: `0x${'ef'.repeat(32)}` } } },
    { name: 'wrong primary block number', options: { primaryBlock: { number: '0xd8', hash } } },
    { name: 'wrong history block number', options: { historyBlock: { number: '0xd6', hash } } },
]) {
    test(`${invalid.name} cannot turn the history result into a verified empty history`, async () => {
        const { rpc, requests } = historyFixture(invalid.options);

        await assert.rejects(rpc('eth_getLogs', [historyFilter]), /confirmar el bloque del historial/);

        assert.equal(requests.filter(request => request.method === 'eth_getLogs').length, 1);
        assert.ok(requests.every(request => request.method !== 'eth_getLogs' || request.provider === 'history'));
    });
}

test('a malformed history response is rejected instead of returning an empty array', async () => {
    const { rpc } = historyFixture({ logs: null });

    await assert.rejects(rpc('eth_getLogs', [historyFilter]), /comprobar el historial/);
});

for (const failureAt of ['history:eth_chainId', 'history:eth_getLogs', 'primary:eth_getBlockByNumber', 'history:eth_getBlockByNumber']) {
    test(`HTTP failure at ${failureAt} fails closed without a retry or history fallback`, async () => {
        const { rpc, requests, warnings } = historyFixture({ failureAt });

        await assert.rejects(rpc('eth_getLogs', [historyFilter]), /No se pudo consultar/);

        assert.equal(requests.filter(request => `${request.provider}:${request.method}` === failureAt).length, 1);
        assert.ok(requests.every(request => request.method !== 'eth_getLogs' || request.provider === 'history'));
        assert.deepEqual(warnings, [['MX$ Mainnet: lectura HTTP rechazada', { method: failureAt.split(':')[1], status: 429 }]]);
    });
}

function deferred() {
    let resolve, reject;
    const promise = new Promise((done, fail) => { resolve = done; reject = fail; });
    return { promise, resolve, reject };
}

for (const stage of ['fetch', 'json']) {
    test(`a stalled initial ${stage} releases loading and permits a fresh retry without accepting its late response`, async t => {
        const old = deferred();
        let first = true;
        const { page, ui, calls, fetchCalls, walletCalls } = await setup(t, { readTimeoutMs: 15,
            configResponse: () => {
                if (!first) return { ok: true, json: async () => configuration };
                return stage === 'fetch' ? old.promise : { ok: true, json: () => old.promise };
            },
        });

        assert.equal(ui.messageDialog.open, true);
        assert.match(ui.messageText.textContent, /consulta tardó demasiado/);
        assert.equal(ui.ethBalance.textContent, '—');
        assert.equal(ui.refresh.disabled, false);
        assert.equal(ui.refresh.textContent, 'Reintentar');
        assert.deepEqual(calls, []);
        assert.ok(fetchCalls.every(call => call.options.signal.aborted));
        ui.closeMessage.dispatchEvent(new Event('click'));
        first = false;

        await page.refresh();
        old.resolve(stage === 'fetch' ? { ok: true, json: async () => ({ ...configuration, chainId: 1 }) } : { ...configuration, chainId: 1 });
        await new Promise(setImmediate);

        assert.equal(ui.messageDialog.open, false);
        assert.equal(ui.ethBalance.textContent, '0.01');
        assert.equal(ui.refresh.disabled, false);
        assert.equal(ui.refresh.textContent, 'Actualizar');
        assert.deepEqual(calls, ['refresh']);
        assert.deepEqual(walletCalls, []);
    });
}

test('a timed-out refresh clears stale balances and a late result cannot overwrite a successful retry', async t => {
    const { page, ui, session, walletCalls } = await setup(t, { readTimeoutMs: 15 });
    await page.connect();
    const original = session.refresh.bind(session);
    const old = deferred();
    session.refresh = () => old.promise;

    await page.refresh();

    assert.equal(session.connected, false);
    assert.equal(session.prepared, null);
    assert.equal(ui.ethBalance.textContent, '—');
    assert.equal(ui.reviewDeploy.disabled, true);
    assert.equal(ui.refresh.disabled, false);
    assert.match(ui.messageText.textContent, /consulta tardó demasiado/);
    ui.closeMessage.dispatchEvent(new Event('click'));
    session.refresh = original;
    await page.refresh();
    old.resolve({ phase: 'complete', contractAddress, supply: '999', treasuryBalance: '999', ethBalance: '999' });
    await new Promise(setImmediate);

    assert.equal(ui.ethBalance.textContent, '0.01');
    assert.equal(ui.supply.textContent, '—');
    assert.equal(ui.messageDialog.open, false);
    assert.equal(walletCalls.some(call => call.method === 'eth_sendTransaction'), false);
});

test('a timed-out review cannot reopen or replace a later review', async t => {
    const { page, ui, session, walletCalls } = await setup(t, { readTimeoutMs: 15 });
    await page.connect();
    const original = session.review.bind(session);
    const old = deferred();
    session.review = () => old.promise;

    await page.review('deploy');

    assert.equal(ui.reviewDialog.open, false);
    assert.equal(session.prepared, null);
    assert.equal(ui.confirm.disabled, true);
    ui.closeMessage.dispatchEvent(new Event('click'));
    session.review = original;
    await page.connect();
    await page.review('deploy');
    old.resolve({ kind: 'mint', adminAddress: contractAddress, amount: '999', contractAddress });
    await new Promise(setImmediate);

    assert.equal(ui.reviewDialog.open, true);
    assert.equal(ui.reviewOperation.textContent, 'Crear contrato MX$');
    assert.equal(ui.reviewAmount.textContent, '0 MX$');
    assert.equal(ui.reviewTreasury.textContent, ADMIN_ADDRESS);
    assert.equal(walletCalls.some(call => call.method === 'eth_sendTransaction'), false);
});

for (const operation of ['check', 'recover']) {
    test(`a stalled ${operation} preserves the pending journal and permits recovery without sending again`, async t => {
        const previousRecord = { kind: 'deploy', state: 'pending', hash };
        const { page, ui, session, model, calls, walletCalls } = await setup(t, { readTimeoutMs: 15, previousRecord });
        const old = deferred();
        session[operation] = () => old.promise;
        ui.recoveryHash.value = hash;
        const initialRefreshes = calls.filter(call => call === 'refresh').length;

        await page[operation]();

        assert.equal(ui.messageDialog.open, true);
        assert.equal(ui.ethBalance.textContent, '—');
        assert.equal(ui.check.disabled, false);
        assert.equal(ui.recover.disabled, false);
        assert.equal(ui.reviewDeploy.disabled, true);
        assert.deepEqual(model.record, previousRecord);
        old.resolve({ ...previousRecord, state: 'confirmed' });
        await new Promise(setImmediate);
        assert.equal(calls.filter(call => call === 'refresh').length, initialRefreshes);
        assert.equal(ui.operationTitle.textContent, 'Pendiente de confirmación');
        assert.deepEqual(walletCalls, []);
    });
}

test('a wallet signature wait is labeled distinctly and is never cancelled or retried by the read deadline', async t => {
    const { page, ui, session, model, walletCalls } = await setup(t, { readTimeoutMs: 15 });
    await page.connect();
    await page.review('deploy');
    const signature = deferred(), confirmation = deferred();
    model.sendGate = signature.promise;
    session.check = () => confirmation.promise;

    const signing = page.confirm();
    await new Promise(resolve => setTimeout(resolve, 35));

    assert.equal(ui.connectionStatus.textContent, 'Esperando MetaMask');
    assert.equal(ui.messageDialog.open, false);
    assert.equal(ui.connect.disabled, true);
    assert.equal(model.record.state, 'signing');
    assert.equal(walletCalls.filter(call => call.method === 'eth_sendTransaction').length, 1);
    signature.resolve();
    await new Promise(setImmediate);
    assert.equal(ui.connectionStatus.textContent, 'Consultando…');
    confirmation.resolve(null);
    await signing;
    assert.equal(ui.connectionStatus.textContent, 'Operación pendiente');
    assert.equal(walletCalls.filter(call => call.method === 'eth_sendTransaction').length, 1);
});

test('closing the page cancels the active read without opening an error popup later', async t => {
    const { page, ui, session } = await setup(t, { readTimeoutMs: 60000 });
    const old = deferred();
    session.refresh = () => old.promise;
    const reading = page.refresh();
    await new Promise(setImmediate);

    page.destroy();
    await reading;
    old.resolve({ ethBalance: '999' });
    await new Promise(setImmediate);

    assert.equal(ui.messageDialog.open, false);
    assert.notEqual(ui.ethBalance.textContent, '999');
});

test('cancellation reaches an active public fetch and prevents new requests on an already aborted context', async () => {
    const controller = new AbortController();
    const cancellation = new Error('Consulta cancelada');
    let calls = 0, signal;
    const rpc = createMainnetReadRpc({ fetch: async (_, options) => {
        calls++;
        signal = options.signal;
        return new Promise((_, reject) => signal.addEventListener('abort', () => reject(signal.reason), { once: true }));
    } });

    const reading = rpc('eth_getBalance', [ADMIN_ADDRESS, '0x10'], { signal: controller.signal });
    controller.abort(cancellation);

    await assert.rejects(reading, error => error === cancellation);
    await assert.rejects(rpc('eth_getBalance', [ADMIN_ADDRESS, '0x10'], { signal: controller.signal }), error => error === cancellation);
    assert.equal(signal.aborted, true);
    assert.equal(calls, 1);
});

test('cancellation during missing-block backoff prevents another read attempt', async () => {
    const controller = new AbortController();
    let calls = 0;
    const rpc = createMainnetReadRpc({ fetch: async () => {
        calls++;
        return { ok: true, json: async () => ({ error: { code: -32001, message: 'block not found: 0x10' } }) };
    }, warn: () => {}, wait: async () => controller.abort(new Error('Consulta cancelada')) });

    await assert.rejects(rpc('eth_getBalance', [ADMIN_ADDRESS, '0x10'], { signal: controller.signal }), /Consulta cancelada/);

    assert.equal(calls, 1);
});

test('a cancelled history body cannot start canonical block reads when it resolves late', async () => {
    const controller = new AbortController(), body = deferred();
    const methods = [];
    const rpc = createMainnetReadRpc({ fetch: async (_, options) => {
        const { method } = JSON.parse(options.body);
        methods.push(method);
        if (method === 'eth_chainId') return { ok: true, json: async () => ({ result: '0x2105' }) };
        return { ok: true, json: () => body.promise };
    } });
    const reading = rpc('eth_getLogs', [historyFilter], { signal: controller.signal });
    await new Promise(setImmediate);
    controller.abort(new Error('Consulta cancelada'));
    body.resolve({ result: [] });

    await assert.rejects(reading, /Consulta cancelada/);

    assert.deepEqual(methods, ['eth_chainId', 'eth_getLogs']);
});
