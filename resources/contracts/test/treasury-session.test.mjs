const TREASURY_STORAGE_KEY = treasuryStorageKey(CONTRACT_ADDRESS);
import { CONTRACT_ADDRESS } from './mx-dollar-fixture.mjs';
const ISSUANCE_STORAGE_KEY = issuanceStorageKey(CONTRACT_ADDRESS);
import assert from 'node:assert/strict';
import test from 'node:test';
import { ADMIN_ADDRESS, CHAIN_ID } from '../web/deployment.mjs';
import { issuanceStorageKey, IssuanceSession } from '../web/issuance-session.mjs';
import { treasuryStorageKey } from '../web/treasury-session.mjs';
import { TREASURY_OPERATIONS, makeTreasuryTransaction } from '../web/treasury-contract.mjs';
import { directConfirmation, hash, otherHash, recipient, setup, sharedState, sponsoredConfirmation } from './treasury-fixtures.mjs';

function allow(context, kind) {
    context.state.minter = kind === 'grant' ? 0n : 1n;
    context.state.pauser = kind === 'grant-pauser' ? 0n : 1n;
    context.state.paused = kind === 'unpause' ? 1n : 0n;
}

async function review(context, kind) {
    allow(context, kind);
    return context.session.review(kind, ['mint', 'transfer', 'burn'].includes(kind) ? '25.5' : '', kind === 'transfer' ? recipient : undefined);
}

test('treasury reads verified supply, treasury balance, roles and pause state from one block', async () => {
    const context = setup();
    const state = await context.session.readState();
    assert.deepEqual(state, {
        admin: BigInt(ADMIN_ADDRESS), decimals: 6n, supply: 1000_000000n, balance: 500_000000n,
        minter: 1n, pauser: 1n, paused: 0n, ethBalance: BigInt(context.state.ethBalance),
    });
    assert.equal(context.rpcCalls.filter(call => call.method === 'eth_call').length, 7);
    for (const call of context.rpcCalls.filter(call => ['eth_getCode', 'eth_getBalance', 'eth_call'].includes(call.method))) {
        assert.equal(call.params.at(-1), '0x10');
    }
    assert.equal(context.walletCalls.length, 0);
});

test('treasury rejects changed contract identity, malformed roles and non-testnet providers', async () => {
    for (const change of [{ code: '0x6000' }, { rpcChain: '0x2105' }, { admin: BigInt(recipient) },
        { decimals: 18n }, { minter: 2n }, { pauser: 2n }, { paused: 2n }]) {
        const context = setup();
        Object.assign(context.state, change);
        await assert.rejects(context.session.readState());
        assert.equal(context.sends().length, 0);
    }
});

test('transfer review captures an immutable recipient and precise amount without signing', async () => {
    const context = setup();
    const prepared = await context.session.review('transfer', ' 25.000001 ', ` ${recipient} `);
    assert.deepEqual(prepared, { kind: 'transfer', amount: '25000001', recipient, revision: 0 });
    assert.ok(Object.isFrozen(prepared));
    assert.throws(() => { prepared.recipient = ADMIN_ADDRESS; }, TypeError);
    assert.throws(() => { prepared.amount = '999999999'; }, TypeError);
    assert.equal(context.session.record(), null);
    assert.equal(context.sends().length, 0);
    assert.equal(context.walletCalls.filter(call => call.method === 'eth_estimateGas').length, 1);
});

test('every treasury operation is journaled before signing and submitted exactly once', async () => {
    for (const kind of TREASURY_OPERATIONS) {
        const context = setup();
        const prepared = await review(context, kind);
        context.state.beforeWallet = request => {
            if (request.method !== 'eth_sendTransaction') return;
            const record = context.session.record();
            assert.equal(record.state, 'signing');
            assert.equal(record.kind, kind);
            assert.equal(record.amount, prepared.amount);
            assert.equal(record.recipient, prepared.recipient);
        };
        const record = await context.session.send();
        assert.equal(record.state, 'pending');
        assert.equal(record.hash, hash);
        assert.equal(record.walletHash, hash);
        assert.equal(record.amount, prepared.amount);
        assert.equal(record.recipient, prepared.recipient);
        const expected = makeTreasuryTransaction({ contractAddress: CONTRACT_ADDRESS, ...prepared, account: ADMIN_ADDRESS, chainId: CHAIN_ID });
        assert.deepEqual(context.sends()[0].params[0], { ...expected, nonce: '0x1' });
        await assert.rejects(context.session.send(), /Revisa nuevamente/);
        await assert.rejects(context.session.review('mint', '1'), /solicitud pendiente/);
        assert.equal(context.sends().length, 1);
    }
});

test('burn and transfer cannot exceed treasury holdings or operate while paused', async () => {
    for (const kind of ['burn', 'transfer']) {
        for (const change of [{ balance: 24999999n }, { paused: 1n }]) {
            const context = setup();
            Object.assign(context.state, change);
            await assert.rejects(context.session.review(kind, '25', kind === 'transfer' ? recipient : undefined), /saldo disponible|pausado/);
            assert.equal(context.session.record(), null);
            assert.equal(context.sends().length, 0);
        }
        const exact = setup();
        exact.state.balance = 25000000n;
        await exact.session.review(kind, '25', kind === 'transfer' ? recipient : undefined);
        assert.equal(exact.sends().length, 0);
    }
});

test('pausing requires a separate role and only changes an opposite current state', async () => {
    for (const [kind, change, message] of [
        ['pause', { pauser: 0n }, /permiso de pausa/],
        ['unpause', { pauser: 0n, paused: 1n }, /permiso de pausa/],
        ['pause', { paused: 1n }, /ya está pausado/],
        ['unpause', { paused: 0n }, /ya está activo/],
        ['grant-pauser', { pauser: 1n }, /ya está habilitado/],
    ]) {
        const context = setup();
        Object.assign(context.state, change);
        await assert.rejects(context.session.review(kind), message);
        assert.equal(context.session.record(), null);
        assert.equal(context.sends().length, 0);
    }
});

test('changed balance, pause or role after review prevents a signature', async () => {
    for (const [kind, change] of [
        ['burn', { balance: 0n }], ['transfer', { balance: 0n }], ['transfer', { paused: 1n }],
        ['mint', { minter: 0n }], ['pause', { pauser: 0n }], ['unpause', { pauser: 0n }],
        ['grant-pauser', { pauser: 1n }], ['pause', { paused: 1n }], ['unpause', { paused: 0n }],
    ]) {
        const context = setup();
        await review(context, kind);
        Object.assign(context.state, change);
        await assert.rejects(context.session.send());
        assert.equal(context.session.record(), null);
        assert.equal(context.sends().length, 0);
    }
});

test('all treasury operations preserve the account and chain through final review', async () => {
    for (const kind of TREASURY_OPERATIONS) {
        for (const change of [{ account: recipient }, { chain: '0x2105' }]) {
            const context = setup();
            await review(context, kind);
            context.state.beforeWallet = request => {
                if (request.method === 'eth_estimateGas') Object.assign(context.state, change);
            };
            await assert.rejects(context.session.send(), /administradora|Base Sepolia/);
            assert.equal(context.session.record(), null);
            assert.equal(context.sends().length, 0);
        }
    }
    const context = setup();
    await review(context, 'burn');
    context.session.invalidate();
    await assert.rejects(context.session.send(), /Revisa nuevamente/);
});

test('a pending treasury operation blocks the existing issuance session and other treasury tabs', async () => {
    assert.equal(TREASURY_STORAGE_KEY, ISSUANCE_STORAGE_KEY);
    const shared = sharedState();
    const first = setup(shared);
    const second = setup(shared);
    const legacy = setup(shared, IssuanceSession);
    await review(first, 'burn');
    await review(second, 'mint');
    const entered = Promise.withResolvers();
    const release = Promise.withResolvers();
    first.state.beforeWallet = async request => {
        if (request.method === 'eth_sendTransaction') {
            entered.resolve();
            await release.promise;
        }
    };
    const sending = first.session.send();
    await entered.promise;
    await assert.rejects(second.session.send(), /otra pestaña/);
    await assert.rejects(legacy.session.review('mint', '1'), /solicitud pendiente/);
    release.resolve();
    await sending;
    await assert.rejects(second.session.review('mint', '1'), /solicitud pendiente/);
    assert.equal(legacy.session.record().kind, 'burn');
    assert.equal(first.sends().length, 1);
    assert.equal(second.sends().length, 0);
    assert.equal(legacy.sends().length, 0);
});

test('an ambiguous wallet result remains blocked after reload without retries or clearing the journal', async () => {
    const context = setup();
    await review(context, 'transfer');
    context.state.sendError = new Error('Lost wallet response');
    await assert.rejects(context.session.send(), /Lost wallet response/);
    const before = context.shared.storage.getItem(TREASURY_STORAGE_KEY);
    const reloaded = setup(context.shared);
    await assert.rejects(reloaded.session.review('transfer', '25.5', recipient), /solicitud pendiente/);
    await assert.rejects(reloaded.session.reviewRetry(), /No se repetirá/);
    assert.equal((await reloaded.session.check()).state, 'signing');
    assert.equal(context.shared.storage.getItem(TREASURY_STORAGE_KEY), before);
    assert.equal(context.sends().length, 1);
    assert.equal(reloaded.sends().length, 0);
});

test('confirmed direct operations and wallet-bound sponsored operations resolve each treasury kind', async () => {
    for (const kind of TREASURY_OPERATIONS) {
        for (const fixture of [directConfirmation(kind), sponsoredConfirmation(kind)]) {
            const context = setup();
            await review(context, kind);
            context.state.sendResult = fixture.record.hash;
            await context.session.send();
            Object.assign(context.state, { transaction: fixture.transaction, receipt: fixture.receipt });
            const result = await context.session.check();
            assert.equal(result.state, 'confirmed');
            assert.equal(result.hash, fixture.record.hash);
            assert.equal(context.sends().length, 1);
        }
    }
});

test('pending checks never release an unconfirmed operation or resubmit it', async () => {
    const context = setup();
    await review(context, 'burn');
    await context.session.send();
    const before = context.shared.storage.getItem(TREASURY_STORAGE_KEY);
    assert.equal((await context.session.check()).state, 'pending');
    assert.equal(context.shared.storage.getItem(TREASURY_STORAGE_KEY), before);
    assert.equal(context.sends().length, 1);
});

test('recovery cannot claim an unrelated earlier sponsored operation after a lost wallet response', async () => {
    const context = setup();
    await review(context, 'burn');
    context.state.sendError = new Error('Lost wallet response');
    await assert.rejects(context.session.send());
    const fixture = sponsoredConfirmation('burn');
    Object.assign(context.state, { transaction: fixture.transaction, receipt: fixture.receipt });
    await assert.rejects(context.session.recover(fixture.record.hash));
    assert.equal(context.session.record().state, 'signing');
    assert.equal(context.sends().length, 1);
});

test('direct recovery is tied to the recorded amount, recipient and nonce', async () => {
    const context = setup();
    await review(context, 'transfer');
    context.state.sendError = new Error('Lost wallet response');
    await assert.rejects(context.session.send());
    const fixture = directConfirmation('transfer');
    fixture.transaction.nonce = '0x0';
    Object.assign(context.state, { transaction: fixture.transaction, receipt: fixture.receipt });
    await assert.rejects(context.session.recover(hash), /número de operación/);
    assert.equal(context.session.record().state, 'signing');
    fixture.transaction.nonce = '0x1';
    assert.equal((await context.session.recover(hash)).state, 'confirmed');
    assert.equal(context.sends().length, 1);
});

test('explicit wallet rejection is recorded and a mismatched stored wallet hash fails closed', async () => {
    const context = setup();
    await review(context, 'pause');
    context.state.sendError = Object.assign(new Error('Rejected'), { code: 4001 });
    await assert.rejects(context.session.send(), error => error.code === 4001);
    assert.equal(context.session.record().state, 'cancelled');
    await review(context, 'pause');
    assert.equal(context.sends().length, 1);
    context.state.sendError = null;
    await context.session.send();
    const record = context.session.record();
    context.shared.storage.setItem(TREASURY_STORAGE_KEY, JSON.stringify({ ...record, walletHash: otherHash }));
    assert.throws(() => context.session.record(), /solicitud anterior/);
    await assert.rejects(context.session.review('mint', '1'));
});
