import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { ADMIN_ADDRESS, CHAIN_ID, PILOT_STORAGE_KEY, INITIAL_MINT_UNITS, makeDeploymentTransaction,
    validateMainnetConfig } from '../web/mainnet-deployment.mjs';
import { contractReadData, issuanceEvent, makeIssuanceTransaction } from '../web/mainnet-issuance-contract.mjs';
import { MainnetPilotSession } from '../web/mainnet-pilot-session.mjs';
import { CONTRACT_ADDRESS, LEGACY_CONTRACT_ADDRESS, sponsoredFixture } from './mx-dollar-fixture.mjs';
import { validateContractAddress as validateSepoliaContractAddress } from '../web/issuance-contract.mjs';

const artifact = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
const config = { chainId: 8453, network: 'base-mainnet', rpcUrl: 'https://mainnet.base.org', contractAddress: null, deploymentBlock: null,
    adminAddress: ADMIN_ADDRESS, treasuryAddress: ADMIN_ADDRESS, decimals: 6, initialMint: '1000', initialMintUnits: INITIAL_MINT_UNITS };
const transactionHash = `0x${'ab'.repeat(32)}`;
const blockHash = `0x${'cd'.repeat(32)}`;
const otherAddress = '0x1111111111111111111111111111111111111111';
const word = value => `0x${BigInt(value).toString(16).padStart(64, '0')}`;
const abiString = text => `0x${(32).toString(16).padStart(64, '0')}${text.length.toString(16).padStart(64, '0')}${Buffer.from(text).toString('hex').padEnd(64, '0')}`;

function sharedState() {
    const values = new Map();
    let locked = false;
    return {
        storage: { getItem: key => values.get(key) ?? null, setItem: (key, value) => values.set(key, value) },
        withLock: async action => {
            if (locked) throw new Error('Another tab holds the lock.');
            locked = true;
            try { return await action(); } finally { locked = false; }
        },
    };
}

function setup({ deployed = false, shared = sharedState(), configuration = {}, contractAddress = CONTRACT_ADDRESS, sessionOptions = {} } = {}) {
    const state = { account: ADMIN_ADDRESS, chain: CHAIN_ID, rpcChain: CHAIN_ID, code: artifact.deployedBytecode,
        admin: BigInt(ADMIN_ADDRESS), decimals: 6n, supply: 0n, balance: 0n, minter: 0n, paused: 0n,
        name: abiString('Feria MX$'), symbol: abiString('MX$'), previousCode: '0x', creationBlock: 10,
        ethBalance: '0x100000000000000', latestBlock: '0x14', logs: [], nonce: '0x1', receipt: null, transaction: null,
        canonicalBlockHash: blockHash, beforeWallet: null, beforeRpc: null, sendError: null, sendResult: transactionHash };
    const walletCalls = [], rpcCalls = [];
    const wallet = new EventEmitter();
    wallet.request = async request => {
        walletCalls.push(request);
        await state.beforeWallet?.(request);
        switch (request.method) {
            case 'eth_requestAccounts':
            case 'eth_accounts': return [state.account];
            case 'eth_chainId': return state.chain;
            case 'wallet_switchEthereumChain': state.chain = request.params[0].chainId; wallet.emit('chainChanged', state.chain); return null;
            case 'eth_estimateGas': return '0x10000';
            case 'eth_getTransactionCount': return state.nonce;
            case 'eth_sendTransaction': if (state.sendError) throw state.sendError; return state.sendResult;
            default: throw new Error(`Unexpected wallet request ${request.method}`);
        }
    };
    const reads = new Map(['admin', 'decimals', 'supply', 'balance', 'minter', 'paused'].map(kind => [contractReadData(kind), kind]));
    const rpc = async (method, params = [], options = {}) => {
        rpcCalls.push({ method, params, signal: options.signal });
        await state.beforeRpc?.(method, params);
        switch (method) {
            case 'eth_chainId': return state.rpcChain;
            case 'eth_blockNumber': return state.latestBlock;
            case 'eth_getBalance': return state.ethBalance;
            case 'eth_getCode': return BigInt(params[1]) < BigInt(state.creationBlock) ? state.previousCode : state.code;
            case 'eth_call': {
                assert.equal(params[0].to.toLowerCase(), contractAddress.toLowerCase());
                if (params[0].data === '0x06fdde03') return state.name;
                if (params[0].data === '0x95d89b41') return state.symbol;
                const key = reads.get(params[0].data);
                assert.ok(key, 'only known contract reads');
                return word(state[key]);
            }
            case 'eth_getLogs': return state.logs;
            case 'eth_getTransactionReceipt': return state.receipt;
            case 'eth_getTransactionByHash': return state.transaction;
            case 'eth_getBlockByNumber': return { hash: state.canonicalBlockHash };
            default: throw new Error(`Unexpected public read ${method}`);
        }
    };
    const resolvedConfig = { ...config, ...(deployed ? { contractAddress, deploymentBlock: 10 } : {}), ...configuration };
    const session = new MainnetPilotSession({ rpc, wallet: () => wallet, artifact, config: resolvedConfig, ...shared, ...sessionOptions });
    return { session, state, shared, wallet, walletCalls, rpcCalls, contractAddress, sends: () => walletCalls.filter(call => call.method === 'eth_sendTransaction') };
}

function mine(context, { status = '0x1', hash = transactionHash } = {}) {
    const record = context.session.record();
    const request = record.kind === 'deploy' ? makeDeploymentTransaction(artifact, ADMIN_ADDRESS, CHAIN_ID)
        : makeIssuanceTransaction({ ...record, account: ADMIN_ADDRESS, chainId: CHAIN_ID });
    const minedBlock = record.kind === 'deploy' ? '0xa' : '0x14';
    const logs = status === '0x1' && record.kind !== 'deploy' ? [{ address: context.contractAddress,
        ...issuanceEvent(record, context.contractAddress), transactionHash: hash, blockHash, blockNumber: minedBlock, logIndex: '0x0', removed: false }] : [];
    context.state.transaction = { ...request, hash, input: request.data, to: request.to ?? null, nonce: record.nonce, blockNumber: minedBlock, blockHash };
    context.state.receipt = { transactionHash: hash, from: ADMIN_ADDRESS, to: request.to ?? null, status,
        contractAddress: record.kind === 'deploy' && status === '0x1' ? context.contractAddress : null, blockNumber: minedBlock, blockHash, logs };
    if (status === '0x1' && record.kind === 'grant') context.state.minter = 1n;
    if (status === '0x1' && record.kind === 'mint') context.state.supply = context.state.balance = BigInt(INITIAL_MINT_UNITS);
}

function mintedLog(amount = INITIAL_MINT_UNITS) {
    return { address: CONTRACT_ADDRESS, ...issuanceEvent({ kind: 'mint', amount: INITIAL_MINT_UNITS }, CONTRACT_ADDRESS), data: word(amount),
        transactionHash, blockHash, blockNumber: '0xa', logIndex: '0x0', removed: false };
}

function writeExternalJournal(context) {
    context.shared.storage.setItem(PILOT_STORAGE_KEY, JSON.stringify({ version: 1, chainId: CHAIN_ID,
        adminAddress: ADMIN_ADDRESS.toLowerCase(), latestKind: 'deploy', operations: {
            deploy: { id: 'external-change', kind: 'deploy', state: 'cancelled', nonce: '0x2', chainId: CHAIN_ID },
        } }));
}

function deferred() {
    let resolve;
    const promise = new Promise(done => { resolve = done; });
    return { promise, resolve };
}

function controlledTimers() {
    const pending = new Map();
    let next = 0;
    return {
        setTimeout(callback, delay) { const id = ++next; pending.set(id, { callback, delay }); return id; },
        clearTimeout(id) { pending.delete(id); },
        fire(delay) {
            for (const [id, timer] of [...pending]) {
                if (timer.delay === delay && pending.delete(id)) timer.callback();
            }
        },
        get size() { return pending.size; },
    };
}

const flush = () => new Promise(resolve => setImmediate(resolve));

test('configuration fixes Base Mainnet, the selected treasury and exactly 1000 initial MX$', () => {
    assert.deepEqual(validateMainnetConfig(config), config);
    for (const patch of [{ chainId: 84532 }, { network: 'base-sepolia' }, { rpcUrl: 'https://evil.example' }, { decimals: 18 },
        { adminAddress: otherAddress }, { treasuryAddress: otherAddress }, { initialMint: '1001' }, { initialMintUnits: '1000' },
        { contractAddress: CONTRACT_ADDRESS }, { deploymentBlock: 10 }, { contractAddress: `${CONTRACT_ADDRESS}\n`, deploymentBlock: 10 }]) {
        assert.throws(() => validateMainnetConfig({ ...config, ...patch }));
    }
});

test('initial refresh only reads public state and never connects or signs', async () => {
    const context = setup();
    const state = await context.session.refresh();
    assert.equal(state.phase, 'deploy');
    assert.equal(state.contractAddress, null);
    assert.equal(state.supply, '0');
    assert.equal(context.walletCalls.length, 0);
    assert.equal(context.session.record(), null);
});

test('default timers preserve the browser global receiver when scheduling and cancelling reads', { concurrency: false }, async () => {
    const originalSetTimeout = globalThis.setTimeout;
    const originalClearTimeout = globalThis.clearTimeout;
    let scheduled = 0, cancelled = 0;
    globalThis.setTimeout = function (...args) {
        assert.equal(this, globalThis, 'browser timer needs its global receiver');
        scheduled++;
        return originalSetTimeout.apply(globalThis, args);
    };
    globalThis.clearTimeout = function (...args) {
        assert.equal(this, globalThis, 'browser timer cancellation needs its global receiver');
        cancelled++;
        return originalClearTimeout.apply(globalThis, args);
    };
    try {
        const context = setup();
        await context.session.refresh();
        await context.session.review('deploy');
        assert.ok(scheduled > 0);
        assert.equal(cancelled, scheduled);
        assert.equal(context.session.record(), null);
        assert.equal(context.sends().length, 0);
    } finally {
        globalThis.setTimeout = originalSetTimeout;
        globalThis.clearTimeout = originalClearTimeout;
    }
});

test('a zero ETH balance permits honest review but no simulation, fee quotation or send', async () => {
    const context = setup();
    context.state.ethBalance = '0x0';
    const review = await context.session.review('deploy');
    assert.equal(review.needsFunding, true);
    assert.equal(review.gasEstimate, null);
    assert.equal(review.amount, null);
    assert.equal(review.chainId, 8453);
    assert.equal(context.walletCalls.filter(call => call.method === 'eth_estimateGas').length, 0);
    await assert.rejects(context.session.send(), /Necesitas ETH/);
    assert.equal(context.sends().length, 0);
    assert.equal(context.session.record(), null);
});

test('deploy, explicit grant and exact initial mint each require separate review and confirmation', async () => {
    const context = setup();
    for (const kind of ['deploy', 'grant', 'mint']) {
        assert.equal((await context.session.refresh()).phase, kind);
        await assert.rejects(context.session.send(), /Revisa/);
        const review = await context.session.review(kind);
        assert.equal(review.amount, kind === 'mint' ? '1000' : null);
        assert.equal(context.session.record()?.state ?? null, kind === 'deploy' ? null : 'confirmed');
        await context.session.send();
        assert.equal(context.session.record().state, 'pending');
        await assert.rejects(context.session.review(kind), /pendiente/);
        mine(context);
        assert.equal((await context.session.check()).state, 'confirmed');
    }
    assert.equal(context.sends().length, 3);
    assert.equal((await context.session.refresh()).phase, 'complete');
    assert.equal(context.session.state.supply, '1000');
    assert.equal(context.session.state.treasuryBalance, '1000');
    await assert.rejects(context.session.review('mint'), /completó/);
    assert.equal(context.sends()[2].params[0].value, '0x0');
    assert.equal(context.sends()[2].params[0].chainId, CHAIN_ID);
    assert.equal(context.sends()[2].params[0].data, makeIssuanceTransaction({ kind: 'mint', amount: INITIAL_MINT_UNITS,
        account: ADMIN_ADDRESS, chainId: CHAIN_ID, contractAddress: CONTRACT_ADDRESS }).data);
});

test('configured contract prevents duplicate creation and uses the supplied deployment block', async () => {
    const context = setup({ deployed: true });
    assert.equal((await context.session.refresh()).phase, 'grant');
    await assert.rejects(context.session.review('deploy'), /completó/);
    assert.equal(context.sends().length, 0);
});

test('Mainnet nonce-zero CREATE may share the legacy Sepolia address and recover without redeployment', async () => {
    const context = setup({ contractAddress: LEGACY_CONTRACT_ADDRESS });
    context.state.nonce = '0x0';
    await context.session.review('deploy');
    await context.session.send();
    mine(context);
    const reloaded = setup({ shared: context.shared, contractAddress: LEGACY_CONTRACT_ADDRESS });
    Object.assign(reloaded.state, context.state);
    assert.equal((await reloaded.session.check()).state, 'confirmed');
    assert.equal((await reloaded.session.refresh()).contractAddress, LEGACY_CONTRACT_ADDRESS);
    await assert.rejects(reloaded.session.review('deploy'), /completó/);
    assert.equal(context.sends().length, 1);
    assert.equal(reloaded.sends().length, 0);

    for (const kind of ['grant', 'mint']) {
        assert.equal((await reloaded.session.refresh()).phase, kind);
        await reloaded.session.review(kind);
        await reloaded.session.send();
        assert.equal(reloaded.sends().at(-1).params[0].to, LEGACY_CONTRACT_ADDRESS);
        mine(reloaded);
        assert.equal((await reloaded.session.check()).state, 'confirmed');
    }
    assert.equal((await reloaded.session.refresh()).phase, 'complete');
    assert.equal(reloaded.session.state.treasuryBalance, '1000');
    assert.equal(reloaded.sends().length, 2);

    const configured = setup({ deployed: true, contractAddress: LEGACY_CONTRACT_ADDRESS });
    assert.equal((await configured.session.refresh()).phase, 'grant');
    configured.state.code = '0x6000';
    await assert.rejects(configured.session.refresh(), /creación del contrato/);
    assert.throws(() => validateSepoliaContractAddress(LEGACY_CONTRACT_ADDRESS), /legado/);
});

test('an earlier positive mint blocks first mint even if all tokens have since been burned', async () => {
    const context = setup({ deployed: true });
    context.state.minter = 1n;
    context.state.logs = [mintedLog('1')];
    assert.equal((await context.session.refresh()).phase, 'complete');
    assert.equal(context.session.state.supply, '0');
    await assert.rejects(context.session.review('mint'), /completó/);
});

test('advancing the alleged creation block cannot hide an earlier mint', async () => {
    const context = setup({ deployed: true, configuration: { deploymentBlock: 11 } });
    context.state.minter = 1n;
    await assert.rejects(context.session.refresh(), /bloque configurado/);
    await assert.rejects(context.session.review('mint'), /bloque configurado/);
    assert.equal(context.sends().length, 0);
});

test('mint history scans bounded nonoverlapping windows and fails closed on malformed logs', async () => {
    const context = setup({ deployed: true });
    context.state.latestBlock = '0x271c';
    await context.session.refresh();
    const windows = context.rpcCalls.filter(call => call.method === 'eth_getLogs').map(call => call.params[0]);
    assert.equal(windows.length, 3);
    assert.equal(windows[0].fromBlock, '0xa');
    assert.equal(windows.at(-1).toBlock, '0x271c');
    assert.equal(windows[0].toBlock, '0x1391');
    for (let index = 0; index < windows.length; index++) {
        assert.ok(BigInt(windows[index].toBlock) - BigInt(windows[index].fromBlock) < 5000n);
        if (index > 0) assert.equal(BigInt(windows[index].fromBlock), BigInt(windows[index - 1].toBlock) + 1n);
    }
    for (const patch of [{ removed: true }, { address: otherAddress }, { data: '0x1' }, { blockHash: null }, { topics: [] }, { blockNumber: '0x0' }]) {
        context.state.logs = [{ ...mintedLog(), ...patch }];
        await assert.rejects(context.session.refresh());
    }
});

test('zero-amount mint events do not count as previous issuance', async () => {
    const context = setup({ deployed: true });
    context.state.minter = 1n;
    context.state.logs = [mintedLog('0')];
    assert.equal((await context.session.refresh()).phase, 'mint');
});

test('a positive mint in the final 5000-block window still blocks initial issuance', async () => {
    const context = setup({ deployed: true });
    context.state.minter = 1n;
    context.state.latestBlock = '0x271c';
    context.state.beforeRpc = async (method, params) => {
        if (method === 'eth_getLogs') context.state.logs = BigInt(params[0].fromBlock) === 10010n
            ? [{ ...mintedLog('1'), blockNumber: context.state.latestBlock }] : [];
    };
    assert.equal((await context.session.refresh()).phase, 'complete');
    assert.equal(context.session.state.supply, '0');
    assert.equal(context.rpcCalls.filter(call => call.method === 'eth_getLogs').length, 3);
    await assert.rejects(context.session.review('mint'), /completó/);
    assert.equal(context.sends().length, 0);
});

for (const method of ['eth_accounts', 'eth_chainId', 'eth_estimateGas', 'eth_getTransactionCount']) {
    test(`an unanswered ${method} read times out once and cannot prepare or send after a late response`, async () => {
        const timers = controlledTimers();
        const context = setup({ sessionOptions: { timers } });
        if (method === 'eth_getTransactionCount') await context.session.review('deploy');
        const started = deferred(), release = deferred();
        context.state.beforeWallet = async request => {
            if (request.method === method) { started.resolve(); await release.promise; }
        };
        const action = method === 'eth_getTransactionCount' ? context.session.send() : context.session.review('deploy');
        const rejected = assert.rejects(action, /tardó demasiado/);
        await started.promise;
        timers.fire(25000);
        await rejected;
        assert.equal(context.session.prepared, null);
        assert.equal(context.session.state, null);
        assert.equal(context.session.record(), null);
        assert.equal(context.sends().length, 0);
        assert.equal(context.walletCalls.filter(call => call.method === method).length, 1);
        release.resolve();
        await flush();
        assert.equal(context.session.prepared, null);
        assert.equal(context.sends().length, 0);
        assert.equal(timers.size, 0);
    });
}

test('cancelling a stalled history read aborts its signal and stops later ranges and wallet simulation', async () => {
    const context = setup({ deployed: true });
    context.state.latestBlock = '0x271c';
    const started = deferred(), release = deferred();
    context.state.beforeRpc = async method => {
        if (method === 'eth_getLogs') { started.resolve(); await release.promise; }
    };
    const rejected = assert.rejects(context.session.review('grant'), /cambió/);
    await started.promise;
    const signal = context.rpcCalls.at(-1).signal;
    context.session.invalidate();
    await rejected;
    assert.equal(signal.aborted, true);
    release.resolve();
    await flush();
    assert.equal(context.rpcCalls.filter(call => call.method === 'eth_getLogs').length, 1);
    assert.equal(context.walletCalls.filter(call => call.method === 'eth_estimateGas').length, 0);
    assert.equal(context.sends().length, 0);
    assert.equal(context.session.prepared, null);
    assert.equal(context.session.state, null);
});

test('the pre-signature read budget bounds a hung RPC even when it ignores AbortSignal', async () => {
    const timers = controlledTimers();
    const context = setup({ deployed: true, sessionOptions: { timers } });
    await context.session.review('grant');
    const started = deferred(), release = deferred();
    context.state.beforeRpc = async method => {
        if (method === 'eth_getLogs') { started.resolve(); await release.promise; }
    };
    const rejected = assert.rejects(context.session.send(), /tardó demasiado/);
    await started.promise;
    timers.fire(60000);
    await rejected;
    assert.equal(context.session.record(), null);
    assert.equal(context.session.prepared, null);
    assert.equal(context.sends().length, 0);
    release.resolve();
    await flush();
    assert.equal(context.sends().length, 0);
    assert.equal(context.session.record(), null);
    assert.equal(timers.size, 0);
    context.state.beforeRpc = null;
    await context.session.review('grant');
});

test('confirmation timeout preserves the pending hash and cannot overwrite it when RPC returns late', async () => {
    const timers = controlledTimers();
    const context = setup({ sessionOptions: { timers } });
    await context.session.review('deploy'); await context.session.send(); mine(context);
    const original = context.shared.storage.getItem(PILOT_STORAGE_KEY);
    const started = deferred(), release = deferred();
    context.state.beforeRpc = async method => {
        if (method === 'eth_getTransactionReceipt') { started.resolve(); await release.promise; }
    };
    const rejected = assert.rejects(context.session.check(), /tardó demasiado/);
    await started.promise;
    timers.fire(60000);
    await rejected;
    assert.equal(context.shared.storage.getItem(PILOT_STORAGE_KEY), original);
    assert.equal(context.session.record().state, 'pending');
    release.resolve();
    await flush();
    assert.equal(context.shared.storage.getItem(PILOT_STORAGE_KEY), original);
    await assert.rejects(context.session.review('deploy'), /pendiente/);
    assert.equal(context.sends().length, 1);
    context.state.beforeRpc = null;
    assert.equal((await context.session.check()).state, 'confirmed');
    assert.equal(timers.size, 0);
});

test('the wallet signature has no read deadline and keeps its lock and journal until its result arrives', async () => {
    const timers = controlledTimers();
    const shared = sharedState();
    const waiting = [];
    const context = setup({ shared, sessionOptions: { timers, onWalletWait: value => waiting.push(value) } });
    const second = setup({ shared });
    await context.session.review('deploy');
    const started = deferred(), release = deferred();
    context.state.beforeWallet = async request => {
        if (request.method === 'eth_sendTransaction') { started.resolve(); await release.promise; }
    };
    const pending = context.session.send();
    await started.promise;
    assert.deepEqual(waiting, [true]);
    assert.equal(timers.size, 0);
    timers.fire(25000); timers.fire(60000);
    context.session.invalidate();
    assert.equal(context.session.record().state, 'signing');
    await assert.rejects(second.session.check(), /lock/);
    await assert.rejects(second.session.review('deploy'), /pendiente/);
    assert.equal(context.sends().length, 1);
    release.resolve();
    assert.equal((await pending).state, 'pending');
    assert.deepEqual(waiting, [true, false]);
    assert.equal(context.session.record().hash, transactionHash);
    assert.equal(context.sends().length, 1);
});

for (const method of ['eth_requestAccounts', 'wallet_switchEthereumChain']) {
    test(`${method} waits for the user without a deadline or retry`, async () => {
        const timers = controlledTimers();
        const waiting = [];
        const context = setup({ sessionOptions: { timers, onWalletWait: value => waiting.push(value) } });
        const started = deferred(), release = deferred();
        context.state.beforeWallet = async request => {
            if (request.method === method) { started.resolve(); await release.promise; }
        };
        const pending = method === 'eth_requestAccounts' ? context.session.connect() : context.session.switchNetwork();
        await started.promise;
        assert.deepEqual(waiting, [true]);
        assert.equal(timers.size, 0);
        timers.fire(25000); timers.fire(60000);
        release.resolve();
        await pending;
        assert.deepEqual(waiting, [true, false]);
        assert.equal(context.walletCalls.filter(call => call.method === method).length, 1);
        assert.equal(context.sends().length, 0);
        assert.equal(timers.size, 0);
    });
}

test('wrong wallet account or chain and a wrong public RPC chain cannot authorize review', async () => {
    for (const change of [state => { state.account = otherAddress; }, state => { state.chain = '0x14a34'; },
        state => { state.rpcChain = '0x14a34'; }, state => { state.chain = `${CHAIN_ID}\n`; }]) {
        const context = setup(); change(context.state);
        await assert.rejects(context.session.review('deploy'));
        assert.equal(context.sends().length, 0);
        assert.equal(context.session.record(), null);
    }
});

test('a rejected parallel wallet read cancels its sibling deadline before another operation starts', async () => {
    const timers = controlledTimers();
    const context = setup({ sessionOptions: { timers } });
    const release = deferred();
    context.state.beforeWallet = async request => {
        if (request.method === 'eth_accounts') throw new Error('Wallet unavailable');
        if (request.method === 'eth_chainId') await release.promise;
    };
    await assert.rejects(context.session.review('deploy'), /Wallet unavailable/);
    assert.equal(timers.size, 0);
    context.state.beforeWallet = null;
    await context.session.review('deploy');
    const prepared = context.session.prepared;
    release.resolve();
    timers.fire(25000);
    await flush();
    assert.equal(context.session.prepared, prepared);
    assert.equal(context.sends().length, 0);
});

test('contract runtime, name, symbol, decimals and administrator must match the new candidate', async () => {
    for (const patch of [{ code: '0x12' }, { name: abiString('Feria MX$ Testnet') }, { symbol: abiString('MXNT') },
        { decimals: 18n }, { admin: BigInt(otherAddress) }, { minter: 2n }, { paused: 2n }, { balance: 1n }]) {
        const context = setup({ deployed: true }); Object.assign(context.state, patch);
        await assert.rejects(context.session.refresh());
        assert.equal(context.sends().length, 0);
    }
});

test('paused contract cannot prepare an initial mint', async () => {
    const context = setup({ deployed: true });
    context.state.minter = context.state.paused = 1n;
    await assert.rejects(context.session.review('mint'), /sin pausa/);
});

test('events during asynchronous review invalidate preparation without requesting a send', async () => {
    const context = setup();
    context.state.beforeRpc = async method => { if (method === 'eth_getBalance') context.wallet.emit('chainChanged', CHAIN_ID); };
    await assert.rejects(context.session.review('deploy'), /cambió/);
    assert.equal(context.session.prepared, null);
    assert.equal(context.sends().length, 0);
});

test('account changes without events are rechecked after asynchronous simulation', async () => {
    const context = setup();
    context.state.beforeWallet = async request => { if (request.method === 'eth_estimateGas') context.state.account = otherAddress; };
    await assert.rejects(context.session.review('deploy'), /administradora/);
    assert.equal(context.sends().length, 0);
});

test('disconnect after review clears prepared operation and visible state', async () => {
    const context = setup();
    await context.session.connect();
    await context.session.review('deploy');
    context.wallet.emit('disconnect');
    assert.equal(context.session.connected, false);
    assert.equal(context.session.state, null);
    assert.equal(context.session.prepared, null);
    await assert.rejects(context.session.send(), /Revisa/);
});

test('send rechecks contract state and never issues after another mint becomes visible', async () => {
    const context = setup({ deployed: true });
    context.state.minter = 1n;
    await context.session.review('mint');
    context.state.supply = context.state.balance = 1n;
    await assert.rejects(context.session.send(), /completó/);
    assert.equal(context.sends().length, 0);
});

test('send captures exactly one nonce and rejects malformed pending nonce before journaling', async () => {
    for (const invalid of [null, -1, 1.5, '0x1\n', '1', `0x${'f'.repeat(65)}`]) {
        const context = setup();
        context.state.nonce = invalid;
        await context.session.review('deploy');
        await assert.rejects(context.session.send());
        assert.equal(context.session.record(), null);
        assert.equal(context.sends().length, 0);
    }
});

test('unknown send outcome persists signing and cannot be resent after reload', async () => {
    const context = setup();
    context.state.sendError = new Error('Connection lost after broadcast');
    await context.session.review('deploy');
    await assert.rejects(context.session.send(), /Connection lost/);
    assert.equal(context.session.record().state, 'signing');
    const reloaded = setup({ shared: context.shared });
    await assert.rejects(reloaded.session.review('deploy'), /pendiente/);
    await assert.rejects(reloaded.session.send(), /Revisa/);
    assert.equal(context.sends().length, 1);
    assert.equal(reloaded.sends().length, 0);
});

test('a user rejection is cancelled but requires a new explicit review', async () => {
    const context = setup();
    context.state.sendError = Object.assign(new Error('Rejected'), { code: 4001 });
    await context.session.review('deploy');
    await assert.rejects(context.session.send());
    assert.equal(context.session.record().state, 'cancelled');
    await assert.rejects(context.session.send(), /Revisa/);
    assert.equal(context.sends().length, 1);
});

test('signing journal exists before the wallet receives its transaction request', async () => {
    const context = setup();
    context.state.beforeWallet = async request => {
        if (request.method === 'eth_sendTransaction') assert.equal(context.session.record().state, 'signing');
    };
    await context.session.review('deploy');
    await context.session.send();
    assert.equal(context.session.record().state, 'pending');
});

test('pending operation blocks a separately constructed session sharing storage', async () => {
    const shared = sharedState();
    const first = setup({ shared }), second = setup({ shared });
    await first.session.review('deploy');
    await second.session.review('deploy');
    await first.session.send();
    await assert.rejects(second.session.send(), /pendiente/);
    assert.equal(first.sends().length, 1);
    assert.equal(second.sends().length, 0);
});

test('concurrent tabs cannot both open a signature request while the shared lock is held', async () => {
    const shared = sharedState();
    const first = setup({ shared }), second = setup({ shared });
    let release, started;
    const gate = new Promise(resolve => { release = resolve; });
    const signing = new Promise(resolve => { started = resolve; });
    first.state.beforeWallet = async request => { if (request.method === 'eth_sendTransaction') { started(); await gate; } };
    await first.session.review('deploy');
    await second.session.review('deploy');
    const pending = first.session.send();
    await signing;
    await assert.rejects(second.session.send(), /lock/);
    release();
    await pending;
    assert.equal(first.sends().length, 1);
    assert.equal(second.sends().length, 0);
});

test('journal changes during review or between review and send invalidate the prepared step', async () => {
    const duringReview = setup();
    duringReview.state.beforeWallet = async request => { if (request.method === 'eth_estimateGas') writeExternalJournal(duringReview); };
    await assert.rejects(duringReview.session.review('deploy'), /registro Mainnet cambió/);
    assert.equal(duringReview.session.prepared, null);
    assert.equal(duringReview.sends().length, 0);

    const afterReview = setup();
    await afterReview.session.review('deploy');
    writeExternalJournal(afterReview);
    await assert.rejects(afterReview.session.send(), /registro Mainnet cambió/);
    assert.equal(afterReview.sends().length, 0);
});

test('journal or account changes during send preflight stop before any transaction request', async () => {
    for (const mutation of [context => writeExternalJournal(context), context => { context.state.account = otherAddress; }]) {
        const context = setup();
        await context.session.review('deploy');
        context.state.beforeWallet = async request => { if (request.method === 'eth_getTransactionCount') mutation(context); };
        await assert.rejects(context.session.send());
        assert.equal(context.sends().length, 0);
    }
});

test('late confirmation cannot overwrite a journal replaced while RPC reads were pending', async () => {
    for (const action of ['check', 'recover']) {
        const context = setup();
        await context.session.review('deploy'); await context.session.send(); mine(context);
        context.state.beforeRpc = async method => { if (method === 'eth_getTransactionByHash') writeExternalJournal(context); };
        await assert.rejects(action === 'check' ? context.session.check() : context.session.recover(transactionHash), /registro Mainnet cambió/);
        assert.equal(context.session.record().id, 'external-change');
        assert.equal(context.session.record().state, 'cancelled');
        assert.equal(context.sends().length, 1);
    }
});

test('a late wallet response never overwrites a changed signing journal or triggers another send', async () => {
    const context = setup();
    await context.session.review('deploy');
    context.state.beforeWallet = async request => { if (request.method === 'eth_sendTransaction') writeExternalJournal(context); };
    await assert.rejects(context.session.send(), /registro Mainnet cambió/);
    assert.equal(context.session.record().id, 'external-change');
    await assert.rejects(context.session.send(), /Revisa/);
    assert.equal(context.sends().length, 1);
});

test('unavailable persistent storage prevents the wallet transaction request', async () => {
    const context = setup();
    await context.session.review('deploy');
    context.shared.storage.setItem = () => { throw new Error('Storage full'); };
    await assert.rejects(context.session.send(), /Storage full/);
    assert.equal(context.sends().length, 0);
});

test('a direct deployment with an unknown wallet result can be recovered by its exact receipt', async () => {
    const context = setup();
    context.state.sendError = new Error('Timeout');
    await context.session.review('deploy');
    await assert.rejects(context.session.send());
    mine(context);
    const record = await context.session.recover(transactionHash);
    assert.equal(record.state, 'confirmed');
    assert.equal(record.contractAddress, CONTRACT_ADDRESS);
    assert.equal(record.deploymentBlock, 10);
    assert.equal((await context.session.refresh()).phase, 'grant');
    assert.equal(context.sends().length, 1);
});

test('deployment receipt binds nonce, sender, constructor, chain, runtime and zero initial supply', async () => {
    for (const mutate of [c => { c.state.transaction.nonce = '0x2'; }, c => { c.state.transaction.from = otherAddress; },
        c => { c.state.transaction.input = '0x12'; }, c => { c.state.transaction.chainId = '0x14a34'; },
        c => { c.state.code = '0x12'; }, c => { c.state.supply = 1n; }, c => { c.state.minter = 1n; },
        c => { c.state.receipt.blockHash = `0x${'ef'.repeat(32)}`; }, c => { c.state.canonicalBlockHash = `0x${'ef'.repeat(32)}`; }]) {
        const context = setup();
        await context.session.review('deploy'); await context.session.send(); mine(context); mutate(context);
        await assert.rejects(context.session.check());
        assert.equal(context.session.record().state, 'pending');
    }
});

test('confirmed failures do not become successful deployments', async () => {
    const context = setup();
    await context.session.review('deploy'); await context.session.send(); mine(context, { status: '0x0' });
    assert.equal((await context.session.check()).state, 'failed');
    assert.equal((await context.session.refresh()).phase, 'deploy');
});

test('mint receipt requires exact amount, recipient, nonce and canonical event binding', async () => {
    for (const mutate of [c => { c.state.transaction.nonce = '0x2'; }, c => { c.state.receipt.logs[0].data = word(1); },
        c => { c.state.receipt.logs[0].topics[2] = word(otherAddress); }, c => { c.state.receipt.logs[0].removed = true; },
        c => { c.state.receipt.logs[0].blockHash = `0x${'ef'.repeat(32)}`; }, c => { c.state.receipt.logs[0].blockNumber = '0xa'; },
        c => { delete c.state.receipt.logs[0].transactionHash; }, c => { c.state.receipt.logs.push({ ...c.state.receipt.logs[0] }); }]) {
        const context = setup({ deployed: true }); context.state.minter = 1n;
        await context.session.review('mint'); await context.session.send(); mine(context); mutate(context);
        await assert.rejects(context.session.check());
        assert.equal(context.session.record().state, 'pending');
    }
});

test('a MetaMask sponsored grant is checked against its wallet-bound hash and exact delegated call', async () => {
    const context = setup({ deployed: true });
    const fixture = sponsoredFixture();
    context.state.sendResult = fixture.transaction.hash;
    await context.session.review('grant'); await context.session.send();
    context.state.receipt = fixture.receipt;
    context.state.transaction = { ...fixture.transaction, chainId: CHAIN_ID };
    context.state.canonicalBlockHash = fixture.receipt.blockHash;
    context.state.minter = 1n;
    assert.notEqual(context.state.transaction.from.toLowerCase(), ADMIN_ADDRESS.toLowerCase());
    assert.equal((await context.session.check()).state, 'confirmed');
});

test('foreign chain journals and modified mint amounts cannot be consumed', async () => {
    const context = setup({ deployed: true }); context.state.minter = 1n;
    await context.session.review('mint'); await context.session.send();
    const original = context.shared.storage.getItem(PILOT_STORAGE_KEY);
    for (const mutate of [j => { j.chainId = '0x14a34'; }, j => { j.adminAddress = otherAddress; },
        j => { j.operations.mint.amount = '1000000001'; }, j => { j.operations.mint.contractAddress = otherAddress; },
        j => { j.operations.mint.hash += '\n'; }]) {
        const journal = JSON.parse(original); mutate(journal);
        context.shared.storage.setItem(PILOT_STORAGE_KEY, JSON.stringify(journal));
        assert.throws(() => context.session.record());
    }
});

test('Sepolia journals are neither read nor overwritten', async () => {
    const context = setup();
    const key = `feria.mx-dollar.deployment.0x14a34.${ADMIN_ADDRESS.toLowerCase()}`;
    const value = JSON.stringify({ state: 'pending', hash: transactionHash });
    context.shared.storage.setItem(key, value);
    await context.session.review('deploy');
    assert.equal(context.session.record(), null);
    assert.equal(context.shared.storage.getItem(key), value);
});

test('disconnect and destroy remove listeners and never perform a wallet write', async () => {
    const context = setup();
    await context.session.connect();
    assert.equal(context.wallet.listenerCount('accountsChanged'), 1);
    context.session.destroy();
    assert.equal(context.wallet.listenerCount('accountsChanged'), 0);
    assert.equal(context.wallet.listenerCount('chainChanged'), 0);
    assert.equal(context.wallet.listenerCount('disconnect'), 0);
    await assert.rejects(context.session.review('deploy'), /cerrada/);
    assert.equal(context.sends().length, 0);
});
