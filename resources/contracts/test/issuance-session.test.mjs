const ISSUANCE_STORAGE_KEY = issuanceStorageKey(CONTRACT_ADDRESS);
import { CONTRACT_ADDRESS, LEGACY_CONTRACT_ADDRESS, sponsoredFixture } from './mx-dollar-fixture.mjs';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { keccak_256 } from '@noble/hashes/sha3';

import { ADMIN_ADDRESS, CHAIN_ID } from '../web/deployment.mjs';
import { MINTER_ROLE, contractReadData, makeIssuanceTransaction } from '../web/issuance-contract.mjs';
import { issuanceStorageKey, IssuanceSession } from '../web/issuance-session.mjs';

const artifact = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json', import.meta.url), 'utf8'));
const sponsoredGrant = sponsoredFixture();
const otherAddress = '0x1111111111111111111111111111111111111111';
const transactionHash = `0x${'ab'.repeat(32)}`;
const otherHash = `0x${'cd'.repeat(32)}`;
const word = value => `0x${BigInt(value).toString(16).padStart(64, '0')}`;
const eventTopic = signature => `0x${Buffer.from(keccak_256(new TextEncoder().encode(signature))).toString('hex')}`;

function sharedState() {
    const values = new Map();
    let locked = false;
    return {
        storage: {
            getItem: key => values.get(key) ?? null,
            setItem: (key, value) => values.set(key, value),
        },
        withLock: async callback => {
            if (locked) throw new Error('Hay una solicitud abierta en otra pestaña.');
            locked = true;
            try {
                return await callback();
            } finally {
                locked = false;
            }
        },
    };
}

function setup(shared = sharedState()) {
    const state = {
        account: ADMIN_ADDRESS, chain: CHAIN_ID, rpcChain: CHAIN_ID, code: artifact.deployedBytecode,
        admin: BigInt(ADMIN_ADDRESS), decimals: 6n, supply: 0n, balance: 0n, minter: 0n, paused: 0n,
        ethBalance: '0x18da6273c780f', nonce: 1, latestNonce: '0x1', pendingNonce: '0x1', receipt: null, transaction: null,
        rpcError: null, sendError: null, sendResult: transactionHash,
        beforeRpc: null, beforeWallet: null,
    };
    const walletCalls = [];
    const rpcCalls = [];
    const reads = new Map(['admin', 'decimals', 'supply', 'balance', 'minter', 'paused'].map(kind => [contractReadData(kind), kind]));
    const wallet = {
        request: async request => {
            walletCalls.push(request);
            await state.beforeWallet?.(request);
            switch (request.method) {
                case 'eth_accounts': return [state.account];
                case 'eth_chainId': return state.chain;
                case 'eth_estimateGas': return '0x10000';
                case 'eth_getTransactionCount': return state.nonce;
                case 'eth_sendTransaction':
                    if (state.sendError) throw state.sendError;
                    return state.sendResult;
                default: throw new Error(`Unexpected wallet request: ${request.method}`);
            }
        },
    };
    const rpc = async (method, params = []) => {
        rpcCalls.push({ method, params });
        await state.beforeRpc?.(method, params);
        if (state.rpcError) throw state.rpcError;
        switch (method) {
            case 'eth_chainId': return state.rpcChain;
            case 'eth_blockNumber': return '0x10';
            case 'eth_getCode': return state.code;
            case 'eth_getBalance': return state.ethBalance;
            case 'eth_getTransactionCount':
                assert.equal(params[0], ADMIN_ADDRESS);
                assert.ok(['latest', 'pending'].includes(params[1]));
                return params[1] === 'latest' ? state.latestNonce : state.pendingNonce;
            case 'eth_call': {
                assert.equal(params[0].to, CONTRACT_ADDRESS);
                const kind = reads.get(params[0].data);
                assert.ok(kind, 'only expected read calls are allowed');
                return word(state[kind]);
            }
            case 'eth_getTransactionReceipt': return state.receipt;
            case 'eth_getTransactionByHash': return state.transaction;
            default: throw new Error(`Unexpected public RPC request: ${method}`);
        }
    };
    const session = new IssuanceSession({ contractAddress: CONTRACT_ADDRESS, rpc, wallet: () => wallet, artifact, ...shared });
    return { session, state, shared, walletCalls, rpcCalls, sends: () => walletCalls.filter(call => call.method === 'eth_sendTransaction') };
}

function mine(context, { hash = transactionHash, status = '0x1', nonce = '0x1' } = {}) {
    const record = context.session.record();
    const request = makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...record, account: ADMIN_ADDRESS, chainId: CHAIN_ID });
    const logs = record.kind === 'mint'
        ? [{ address: CONTRACT_ADDRESS, topics: [eventTopic('Transfer(address,address,uint256)'), word(0n), word(ADMIN_ADDRESS)], data: word(record.amount) }]
        : [{ address: CONTRACT_ADDRESS, topics: [eventTopic('RoleGranted(bytes32,address,address)'), MINTER_ROLE, word(ADMIN_ADDRESS), word(ADMIN_ADDRESS)], data: '0x' }];
    context.state.transaction = { ...request, hash, input: request.data, nonce, blockNumber: '0x10', blockHash: otherHash };
    context.state.receipt = {
        transactionHash: hash, from: ADMIN_ADDRESS, to: CONTRACT_ADDRESS, status,
        contractAddress: null, blockNumber: '0x10', blockHash: otherHash,
        logs: status === '0x1' ? logs : [],
    };
}

test('the MX$ session never consumes or rewrites a legacy token journal', () => {
    const context = setup();
    const legacyKey = `feria.mxnt.issuance.${CHAIN_ID}.${ADMIN_ADDRESS.toLowerCase()}`;
    const legacyRecord = JSON.stringify({ state: 'pending', id: 'legacy', kind: 'mint', amount: '100000000', nonce: '0x1', hash: transactionHash });
    context.shared.storage.setItem(legacyKey, legacyRecord);
    assert.equal(context.session.record(), null);
    assert.equal(context.shared.storage.getItem(legacyKey), legacyRecord);
    assert.equal(context.walletCalls.length, 0);
    assert.notEqual(issuanceStorageKey(CONTRACT_ADDRESS), issuanceStorageKey(otherAddress));
    assert.throws(() => issuanceStorageKey(LEGACY_CONTRACT_ADDRESS), /legado/);
});

test('a journal copied from another deployment or chain cannot authorize an operation', () => {
    const context = setup();
    const valid = { id: 'bound-request', kind: 'grant', nonce: '0x1', state: 'signing', contractAddress: CONTRACT_ADDRESS, chainId: CHAIN_ID };
    for (const patch of [{ contractAddress: otherAddress }, { contractAddress: LEGACY_CONTRACT_ADDRESS },
        { contractAddress: undefined }, { chainId: '0x2105' }, { chainId: undefined }]) {
        context.shared.storage.setItem(ISSUANCE_STORAGE_KEY, JSON.stringify({ ...valid, ...patch }));
        assert.throws(() => context.session.record(), /solicitud anterior/);
    }
    assert.equal(context.walletCalls.length, 0);
});

test('an unset or legacy contract cannot create an issuance session or request wallet access', () => {
    const context = setup();
    for (const contractAddress of [undefined, null, '', LEGACY_CONTRACT_ADDRESS]) {
        assert.throws(() => new IssuanceSession({ contractAddress, artifact, rpc: context.session.rpc,
            wallet: () => { throw new Error('Unexpected wallet access'); }, ...context.shared }));
    }
    assert.equal(context.walletCalls.length, 0);
});

test('review simulates the exact amount without requesting a signature or creating a journal', async () => {
    const context = setup();
    context.state.minter = 1n;

    const operation = await context.session.review('mint', ' 1000.000001 ');

    assert.equal(operation.kind, 'mint');
    assert.equal(operation.amount, '1000000001');
    assert.ok(Object.isFrozen(operation));
    assert.equal(context.session.record(), null);
    assert.equal(context.sends().length, 0);
    assert.equal(context.walletCalls.filter(call => call.method === 'eth_estimateGas').length, 1);
});

test('send requires a fresh review and submits its captured amount only once', async () => {
    const context = setup();
    context.state.minter = 1n;
    await assert.rejects(context.session.send(), /Revisa nuevamente/);
    await context.session.review('mint', '25.5');

    const record = await context.session.send();

    assert.equal(record.state, 'pending');
    assert.equal(record.hash, transactionHash);
    assert.equal(record.walletHash, transactionHash);
    assert.equal(record.amount, '25500000');
    assert.equal(context.sends().length, 1);
    assert.equal(context.sends()[0].params[0].nonce, '0x1');
    assert.equal(context.sends()[0].params[0].to, CONTRACT_ADDRESS);
    assert.equal(context.sends()[0].params[0].value, '0x0');
    await assert.rejects(context.session.send(), /Revisa nuevamente/);
    assert.equal(context.sends().length, 1);
});

test('normalizes MetaMask numeric pending nonces and RPC hexadecimal nonces without rounding', async () => {
    for (const [nonce, expected] of [[0, '0x0'], [1, '0x1'], [15, '0xf'], [256, '0x100'],
        [Number.MAX_SAFE_INTEGER, '0x1fffffffffffff'], ['0x1', '0x1'], ['0x000f', '0xf'], ['0x20000000000001', '0x20000000000001']]) {
        const context = setup();
        context.state.nonce = nonce;
        await context.session.review('grant');

        const record = await context.session.send();

        assert.equal(record.nonce, expected);
        assert.equal(context.sends().length, 1);
        assert.equal(context.sends()[0].params[0].nonce, expected);
    }
});

test('invalid or unsafe wallet nonces never create a journal or request a signature', async () => {
    for (const nonce of [-1, 1.5, NaN, Infinity, Number.MAX_SAFE_INTEGER + 1, null, undefined,
        true, {}, [], '1', '0x', '0x1\n', ' 0x1', '0xgg', `0x${'f'.repeat(65)}`]) {
        const context = setup();
        context.state.nonce = nonce;
        await context.session.review('grant');

        await assert.rejects(context.session.send(), /número de transacción/);

        assert.equal(context.session.record(), null);
        assert.equal(context.sends().length, 0);
    }
});

test('an explicit MetaMask rejection permits a new review but never silently resubmits', async () => {
    const context = setup();
    await context.session.review('grant');
    context.state.sendError = Object.assign(new Error('User rejected'), { code: 4001 });

    await assert.rejects(context.session.send(), error => error.code === 4001);

    assert.equal(context.session.record().state, 'cancelled');
    assert.equal(context.sends().length, 1);
    context.state.sendError = null;
    await context.session.review('grant');
    assert.equal(context.sends().length, 1);
});

test('an unknown wallet outcome remains blocked after reloading the page', async () => {
    const context = setup();
    await context.session.review('grant');
    context.state.sendError = new Error('Wallet disconnected before returning a hash');

    await assert.rejects(context.session.send(), /Wallet disconnected/);
    const reloaded = setup(context.shared);

    assert.equal(reloaded.session.record().state, 'signing');
    await assert.rejects(reloaded.session.review('grant'), /solicitud pendiente/);
    assert.equal(reloaded.sends().length, 0);
    assert.equal(context.sends().length, 1);
});

test('a malformed wallet hash leaves a recoverable signing journal rather than allowing another issue', async () => {
    const context = setup();
    await context.session.review('grant');
    context.state.sendResult = 'invalid';

    await assert.rejects(context.session.send(), /hash válido/);

    assert.equal(context.session.record().state, 'signing');
    await assert.rejects(context.session.review('grant'), /solicitud pendiente/);
    assert.equal(context.sends().length, 1);
});

test('two tabs cannot submit simultaneously and the pending journal blocks the second tab afterward', async () => {
    const shared = sharedState();
    const first = setup(shared);
    const second = setup(shared);
    await first.session.review('grant');
    await second.session.review('grant');
    const entered = Promise.withResolvers();
    const released = Promise.withResolvers();
    first.state.beforeWallet = async request => {
        if (request.method === 'eth_sendTransaction') {
            entered.resolve();
            await released.promise;
        }
    };

    const pending = first.session.send();
    await entered.promise;
    await assert.rejects(second.session.send(), /otra pestaña/);
    released.resolve();
    await pending;

    await assert.rejects(second.session.review('grant'), /solicitud pendiente/);
    assert.equal(first.sends().length, 1);
    assert.equal(second.sends().length, 0);
});

test('network failure during the final verification never requests a signature or writes a journal', async () => {
    const context = setup();
    await context.session.review('grant');
    context.state.rpcError = new Error('RPC unavailable');

    await assert.rejects(context.session.send(), /RPC unavailable/);

    assert.equal(context.sends().length, 0);
    assert.equal(context.session.record(), null);
});

test('minting requires an active minter role and an unpaused contract', async () => {
    for (const state of [{ minter: 0n, paused: 0n }, { minter: 1n, paused: 1n }]) {
        const context = setup();
        Object.assign(context.state, state);

        await assert.rejects(context.session.review('mint', '1'), /permiso de emisión|pausado/);

        assert.equal(context.sends().length, 0);
        assert.equal(context.session.record(), null);
    }
});

test('a revoked role or pause after review is checked again before minting', async () => {
    for (const change of [{ minter: 0n }, { paused: 1n }]) {
        const context = setup();
        context.state.minter = 1n;
        await context.session.review('mint', '1');
        Object.assign(context.state, change);

        await assert.rejects(context.session.send(), /permiso de emisión|pausado/);

        assert.equal(context.sends().length, 0);
        assert.equal(context.session.record(), null);
    }
});

test('an existing minter role does not generate a redundant grant request', async () => {
    const context = setup();
    context.state.minter = 1n;

    await assert.rejects(context.session.review('grant'), /ya está habilitada/);

    assert.equal(context.walletCalls.some(call => call.method === 'eth_estimateGas'), false);
    assert.equal(context.sends().length, 0);
});

test('the supply limit and zero ETH balance stop the operation before signing', async () => {
    for (const change of [{ supply: 2n ** 256n - 1n }, { ethBalance: '0x0' }]) {
        const context = setup();
        Object.assign(context.state, { minter: 1n }, change);

        await assert.rejects(context.session.review('mint', '0.000001'), /suministro|ETH de prueba/);

        assert.equal(context.sends().length, 0);
        assert.equal(context.session.record(), null);
    }
});

test('the RPC chain, runtime, administrator and decimals must match the deployed MX$ contract', async () => {
    for (const change of [{ rpcChain: '0x1' }, { code: '0x6000' }, { admin: BigInt(otherAddress) }, { decimals: 18n }]) {
        const context = setup();
        Object.assign(context.state, change);

        await assert.rejects(context.session.review('grant'), /Base Sepolia|código|administrador/);

        assert.equal(context.sends().length, 0);
        assert.equal(context.session.record(), null);
    }
});

test('a different MetaMask account or chain cannot submit a previously reviewed operation', async () => {
    for (const change of [{ account: otherAddress }, { chain: '0x2105' }]) {
        const context = setup();
        await context.session.review('grant');
        Object.assign(context.state, change);

        await assert.rejects(context.session.send(), /administradora|Base Sepolia/);

        assert.equal(context.sends().length, 0);
        assert.equal(context.session.record(), null);
    }
});

test('an account or chain change while estimating gas is caught before sending', async () => {
    for (const change of [{ account: otherAddress }, { chain: '0x1' }]) {
        const context = setup();
        await context.session.review('grant');
        context.state.beforeWallet = request => {
            if (request.method === 'eth_estimateGas') Object.assign(context.state, change);
        };

        await assert.rejects(context.session.send(), /administradora|Base Sepolia/);

        assert.equal(context.sends().length, 0);
        assert.equal(context.session.record(), null);
    }
});

test('a connection revision invalidated during asynchronous review or send cannot later become valid', async () => {
    const duringReview = setup();
    duringReview.state.beforeRpc = method => {
        if (method === 'eth_getCode') duringReview.session.invalidate();
    };
    await assert.rejects(duringReview.session.review('grant'), /conexión cambió/);
    assert.equal(duringReview.sends().length, 0);
    await assert.rejects(duringReview.session.send(), /Revisa nuevamente/);

    const duringSend = setup();
    await duringSend.session.review('grant');
    duringSend.state.beforeWallet = request => {
        if (request.method === 'eth_getTransactionCount') duringSend.session.invalidate();
    };
    await assert.rejects(duringSend.session.send(), /cuenta o la red cambió/);
    assert.equal(duringSend.sends().length, 0);
    assert.equal(duringSend.session.record(), null);
});

test('the signing journal must be persisted before MetaMask is asked to submit', async () => {
    const context = setup();
    await context.session.review('grant');
    context.shared.storage.setItem = () => { throw new Error('Storage unavailable'); };

    await assert.rejects(context.session.send(), /Storage unavailable/);

    assert.equal(context.sends().length, 0);
});

test('pending confirmations retain their journal and never resubmit automatically', async () => {
    const context = setup();
    await context.session.review('grant');
    await context.session.send();
    const before = context.shared.storage.getItem(ISSUANCE_STORAGE_KEY);

    const result = await context.session.check();

    assert.equal(result.state, 'pending');
    assert.equal(context.shared.storage.getItem(ISSUANCE_STORAGE_KEY), before);
    assert.equal(context.sends().length, 1);
});

test('an exact successful mint is confirmed and a reverted transaction becomes failed', async () => {
    for (const [status, expectedState] of [['0x1', 'confirmed'], ['0x0', 'failed']]) {
        const context = setup();
        context.state.minter = 1n;
        await context.session.review('mint', '25.5');
        await context.session.send();
        mine(context, { status });

        const result = await context.session.check();

        assert.equal(result.state, expectedState);
        assert.equal(context.session.record().state, expectedState);
        assert.equal(context.sends().length, 1);
        await context.session.review('mint', '1');
        assert.equal(context.sends().length, 1);
    }
});

test('recovering with a hash from an older identical transaction cannot clear the pending operation', async () => {
    const context = setup();
    context.state.minter = 1n;
    await context.session.review('mint', '25.5');
    context.state.sendError = new Error('Lost response');
    await assert.rejects(context.session.send(), /Lost response/);
    const before = context.shared.storage.getItem(ISSUANCE_STORAGE_KEY);
    mine(context, { hash: otherHash, nonce: '0x0' });

    await assert.rejects(context.session.recover(otherHash), /número de operación registrado/);

    assert.equal(context.shared.storage.getItem(ISSUANCE_STORAGE_KEY), before);
    assert.equal(context.session.record().state, 'signing');
    assert.equal(context.sends().length, 1);
});

test('a lost wallet response can be recovered only from the matching confirmed transaction', async () => {
    const context = setup();
    await context.session.review('grant');
    context.state.sendError = new Error('Lost response');
    await assert.rejects(context.session.send(), /Lost response/);
    mine(context);

    const result = await context.session.recover(transactionHash);

    assert.equal(result.state, 'confirmed');
    assert.equal(result.hash, transactionHash);
    assert.equal(context.session.record().state, 'confirmed');
    assert.equal(context.sends().length, 1);
});

test('corrupt or unexpected persisted records fail closed', async () => {
    for (const raw of ['{', 'null', '{}', JSON.stringify({ state: 'confirmed', id: 'a', nonce: '0x1', kind: 'grant', hash: 'invalid' })]) {
        const context = setup();
        context.shared.storage.setItem(ISSUANCE_STORAGE_KEY, raw);

        await assert.rejects(context.session.review('grant'));

        assert.equal(context.sends().length, 0);
        assert.equal(context.shared.storage.getItem(ISSUANCE_STORAGE_KEY), raw);
    }
});

async function leaveUnknownRequest(context, kind = 'grant', amount = '') {
    await context.session.review(kind, amount);
    context.state.sendError = new Error('Lost response');
    await assert.rejects(context.session.send(), /Lost response/);
    context.state.sendError = null;
    return context.session.record();
}

test('an unknown sponsored signature cannot be resent after reload even when all account nonces are unchanged', async () => {
    const original = setup();
    original.state.minter = 1n;
    const record = await leaveUnknownRequest(original, 'mint', '1000.000001');
    const reloaded = setup(original.shared);
    reloaded.state.minter = 1n;
    const before = original.shared.storage.getItem(ISSUANCE_STORAGE_KEY);

    await assert.rejects(reloaded.session.reviewRetry(), /No se repetirá una firma/);
    await assert.rejects(reloaded.session.send(), /Revisa nuevamente/);
    await assert.rejects(reloaded.session.review('mint', '1000.000001'), /solicitud pendiente/);

    assert.equal(reloaded.sends().length, 0);
    assert.equal(reloaded.session.record().id, record.id);
    assert.equal(reloaded.session.record().amount, '1000000001');
    assert.equal(reloaded.session.record().state, 'signing');
    assert.equal(original.shared.storage.getItem(ISSUANCE_STORAGE_KEY), before);
});

test('a legacy prepared retry cannot request another signature or erase the original unknown result', async () => {
    const context = setup();
    const record = await leaveUnknownRequest(context);
    context.session.prepared = Object.freeze({ kind: 'grant', revision: context.session.revision, retryId: record.id, nonce: record.nonce });
    const before = context.shared.storage.getItem(ISSUANCE_STORAGE_KEY);

    await assert.rejects(context.session.send(), /Revisa nuevamente/);

    assert.equal(context.session.record().state, 'signing');
    assert.equal(context.session.record().id, record.id);
    assert.equal(context.sends().length, 1);
    assert.equal(context.shared.storage.getItem(ISSUANCE_STORAGE_KEY), before);
});

test('the disabled retry action clears any prepared operation without creating a new request', async () => {
    const context = setup();
    await context.session.review('grant');

    await assert.rejects(context.session.reviewRetry(), /No se repetirá una firma/);
    await assert.rejects(context.session.send(), /Revisa nuevamente/);

    assert.equal(context.sends().length, 0);
    assert.equal(context.session.record(), null);
});

function mineCancellation(context, overrides = {}) {
    mine(context, { hash: otherHash });
    context.state.transaction = { ...context.state.transaction, to: ADMIN_ADDRESS, input: '0x', value: '0x0', ...overrides };
    context.state.receipt = { ...context.state.receipt, to: context.state.transaction.to, logs: [] };
}

test('a confirmed zero-value self transfer at the recorded nonce recovers a MetaMask cancellation', async () => {
    const context = setup();
    const record = await leaveUnknownRequest(context);
    mineCancellation(context);

    const result = await context.session.recover(otherHash);

    assert.equal(result.state, 'cancelled');
    assert.equal(result.id, record.id);
    assert.equal(result.hash, otherHash);
    assert.equal(context.session.record().state, 'cancelled');
    await context.session.review('grant');
    assert.equal(context.sends().length, 1);
});

test('another nonce, recipient, chain or nonempty self-transfer cannot be treated as cancellation', async () => {
    for (const change of [{ nonce: '0x0' }, { to: otherAddress }, { chainId: '0x1' }, { input: '0x1234' }, { value: '0x1' }]) {
        const context = setup();
        await leaveUnknownRequest(context);
        const before = context.shared.storage.getItem(ISSUANCE_STORAGE_KEY);
        mineCancellation(context, change);

        await assert.rejects(context.session.recover(otherHash));

        assert.equal(context.shared.storage.getItem(ISSUANCE_STORAGE_KEY), before);
        assert.equal(context.session.record().state, 'signing');
        assert.equal(context.sends().length, 1);
    }
});

test('confirmation without a valid mined block cannot release a pending operation', async () => {
    for (const blockNumber of [undefined, null, '', 'latest', 16]) {
        const context = setup();
        await context.session.review('grant');
        await context.session.send();
        mine(context);
        context.state.receipt.blockNumber = blockNumber;
        const before = context.shared.storage.getItem(ISSUANCE_STORAGE_KEY);

        await assert.rejects(context.session.check(), /bloque válido/);

        assert.equal(context.shared.storage.getItem(ISSUANCE_STORAGE_KEY), before);
        assert.equal(context.sends().length, 1);
    }
});

function useSponsoredGrant(context) {
    context.state.transaction = structuredClone(sponsoredGrant.transaction);
    context.state.receipt = structuredClone(sponsoredGrant.receipt);
}

test('a contract-bound pending journal confirms its recorded sponsored grant despite the relayer sender and nonce', async () => {
    const context = setup();
    const record = { id: 'sponsored-grant', contractAddress: CONTRACT_ADDRESS, chainId: CHAIN_ID, kind: 'grant', nonce: '0x1', state: 'pending', hash: sponsoredGrant.transaction.hash };
    context.shared.storage.setItem(ISSUANCE_STORAGE_KEY, JSON.stringify(record));
    useSponsoredGrant(context);
    assert.notEqual(context.state.transaction.from.toLowerCase(), ADMIN_ADDRESS.toLowerCase());
    assert.notEqual(context.state.transaction.nonce, record.nonce);

    const result = await context.session.check();

    assert.equal(result.state, 'confirmed');
    assert.equal(result.id, record.id);
    assert.equal(result.hash, record.hash);
    assert.equal(context.session.record().state, 'confirmed');
    assert.equal(context.sends().length, 0);
});

test('new pending sponsored transactions are bound to the hash returned by MetaMask', async () => {
    const context = setup();
    context.state.sendResult = sponsoredGrant.transaction.hash;
    await context.session.review('grant');
    const pending = await context.session.send();
    useSponsoredGrant(context);

    const result = await context.session.check();

    assert.equal(pending.walletHash, sponsoredGrant.transaction.hash);
    assert.equal(result.state, 'confirmed');
    assert.equal(result.walletHash, pending.walletHash);
    assert.equal(result.id, pending.id);
    assert.equal(context.session.record().hash, pending.walletHash);
    assert.equal(context.sends().length, 1);
});

test('manual recovery accepts a sponsored receipt only when its hash is the pending wallet result', async () => {
    const context = setup();
    context.state.sendResult = sponsoredGrant.transaction.hash;
    await context.session.review('grant');
    await context.session.send();
    useSponsoredGrant(context);

    const result = await context.session.recover(sponsoredGrant.transaction.hash);

    assert.equal(result.state, 'confirmed');
    assert.equal(context.session.record().walletHash, sponsoredGrant.transaction.hash);
    assert.equal(context.sends().length, 1);
});

test('an arbitrary old sponsored grant cannot resolve signing or another pending request', async () => {
    for (const state of ['signing', 'pending']) {
        const context = setup();
        if (state === 'signing') await leaveUnknownRequest(context);
        else {
            await context.session.review('grant');
            await context.session.send();
        }
        useSponsoredGrant(context);
        const before = context.shared.storage.getItem(ISSUANCE_STORAGE_KEY);

        await assert.rejects(context.session.recover(sponsoredGrant.transaction.hash));

        assert.equal(context.session.record().state, state);
        assert.equal(context.shared.storage.getItem(ISSUANCE_STORAGE_KEY), before);
        assert.equal(context.sends().length, 1);
    }
});

test('a mismatched or malformed persisted wallet hash cannot be used for sponsored confirmation', async () => {
    for (const walletHash of [otherHash, 'invalid', null]) {
        const context = setup();
        const record = { id: 'invalid-wallet-binding', kind: 'grant', nonce: '0x1', state: 'pending', hash: sponsoredGrant.transaction.hash, walletHash };
        const raw = JSON.stringify(record);
        context.shared.storage.setItem(ISSUANCE_STORAGE_KEY, raw);
        useSponsoredGrant(context);

        await assert.rejects(context.session.check(), /solicitud anterior/);

        assert.equal(context.shared.storage.getItem(ISSUANCE_STORAGE_KEY), raw);
        assert.equal(context.sends().length, 0);
    }
});

test('even a matching sponsored event cannot confirm unexpected published contract code', async () => {
    const context = setup();
    context.state.sendResult = sponsoredGrant.transaction.hash;
    await context.session.review('grant');
    await context.session.send();
    useSponsoredGrant(context);
    context.state.code = '0x6000';
    const before = context.shared.storage.getItem(ISSUANCE_STORAGE_KEY);

    await assert.rejects(context.session.check(), /código de MX\$ esperado/);

    assert.equal(context.shared.storage.getItem(ISSUANCE_STORAGE_KEY), before);
    assert.equal(context.sends().length, 1);
});

test('a direct cancellation of a pending transaction clears its superseded wallet hash binding', async () => {
    const context = setup();
    await context.session.review('grant');
    const pending = await context.session.send();
    mineCancellation(context);

    const result = await context.session.recover(otherHash);

    assert.equal(pending.walletHash, transactionHash);
    assert.equal(result.state, 'cancelled');
    assert.equal(result.hash, otherHash);
    assert.equal(result.walletHash, undefined);
    assert.equal(context.session.record().state, 'cancelled');
    assert.equal(context.sends().length, 1);
});
