import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { TreasurySession } from '../web/treasury-session.mjs';
import { hash, otherHash, recipient, setup, sharedState } from './treasury-fixtures.mjs';

const mainnet = {
    chainId: 8453, contractAddress: '0x467f85f4210b285f27a00f82a6d7d4f88770656d',
    artifact: JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8')),
};

function orphan(shared = sharedState(), options = mainnet) {
    const context = setup(shared, TreasurySession, options);
    context.session.save({
        id: 'unsigned-transfer', kind: 'transfer', state: 'signing', nonce: '0x1',
        amount: '25000001', recipient, createdAt: '2026-12-05T14:00:00.000Z',
    });
    context.original = context.shared.storage.getItem(context.session.storageKey);
    context.archiveKey = `${context.session.storageKey}.withdrawn.unsigned-transfer`;
    context.withdraw = (args = {}) => context.session.withdrawUnsignedTransfer({ recordId: 'unsigned-transfer', confirmedUnsigned: true, ...args });
    return context;
}

function unchanged(context) {
    assert.equal(context.shared.storage.getItem(context.session.storageKey), context.original);
    assert.equal(context.shared.storage.getItem(context.archiveKey), null);
    assert.equal(context.sends().length, 0);
}

test('an explicitly unsigned transfer is archived with pinned read evidence and requires a new review', async () => {
    for (const options of [mainnet, {}]) {
        const context = orphan(sharedState(), options);

        const result = await context.withdraw();

        assert.equal(result.state, 'withdrawn');
        assert.equal(result.amount, '25000001');
        assert.equal(result.recipient, recipient);
        assert.equal(result.hash, undefined);
        assert.equal(result.withdrawal.reason, 'user-declared-unsigned');
        assert.equal(result.withdrawal.confirmedUnsigned, true);
        assert.equal(result.withdrawal.archiveKey, context.archiveKey);
        assert.deepEqual(result.withdrawal.evidence.nonces, { block: '0x1', latest: '0x1', pending: '0x1' });
        assert.deepEqual(result.withdrawal.evidence.walletNonces, { latest: '0x1', pending: '0x1' });
        assert.equal(result.withdrawal.evidence.blockNumber, '0x10');
        assert.equal(result.withdrawal.evidence.blockHash, otherHash);
        assert.equal(result.withdrawal.evidence.treasuryBalance, '500000000');
        assert.equal(result.withdrawal.evidence.recipientBalance, '0');
        assert.equal(result.withdrawal.evidence.supply, '1000000000');
        const archive = context.shared.storage.getItem(context.archiveKey);
        assert.deepEqual(JSON.parse(archive), { record: JSON.parse(context.original), withdrawal: result.withdrawal });
        for (const call of context.rpcCalls.filter(call => ['eth_call', 'eth_getCode', 'eth_getBalance'].includes(call.method))) {
            assert.equal(call.params.at(-1), '0x10');
        }
        assert.ok(context.walletCalls.every(call => ['eth_accounts', 'eth_chainId', 'eth_getTransactionCount'].includes(call.method)));
        assert.equal(context.sends().length, 0);
        await assert.rejects(context.session.send(), /Revisa nuevamente/);
        const reloaded = setup(context.shared, TreasurySession, options);
        assert.equal(reloaded.session.record().state, 'withdrawn');
        await reloaded.session.review('transfer', '25.000001', recipient);
        assert.equal(reloaded.sends().length, 0);
        await reloaded.session.send();
        assert.equal(context.shared.storage.getItem(context.archiveKey), archive);
    }
});

test('withdrawal requires a literal declaration and the selected journal id', async () => {
    for (const args of [{ confirmedUnsigned: false }, { confirmedUnsigned: 'true' }, { confirmedUnsigned: undefined }, { recordId: 'another-transfer' }]) {
        const context = orphan();

        await assert.rejects(context.withdraw(args), /Confirma|seleccionado/);

        unchanged(context);
    }
});

test('signed, hashed, non-transfer and malformed operations cannot use unsigned withdrawal', async () => {
    for (const change of [
        { state: 'pending', hash, walletHash: hash }, { state: 'confirmed', hash }, { state: 'failed', hash },
        { state: 'cancelled' }, { kind: 'mint', recipient: undefined }, { state: 'signing', hash },
        { state: 'signing', hash, walletHash: hash }, { amount: '0' }, { recipient: '0x0' },
    ]) {
        const context = orphan();
        context.session.save({ ...context.session.record(), ...change });
        context.original = context.shared.storage.getItem(context.session.storageKey);

        await assert.rejects(context.withdraw());

        unchanged(context);
    }
});

test('a live wallet request holds the shared lock and cannot be withdrawn in another tab', async () => {
    const shared = sharedState();
    const first = setup(shared, TreasurySession, mainnet);
    const second = setup(shared, TreasurySession, mainnet);
    await first.session.review('transfer', '25.000001', recipient);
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
    const record = second.session.record();

    await assert.rejects(second.session.withdrawUnsignedTransfer({ recordId: record.id, confirmedUnsigned: true }), /otra pestaña/);

    assert.deepEqual(second.session.record(), record);
    assert.equal(second.sends().length, 0);
    release.resolve();
    await sending;
});

test('nonces must match the original request on the pinned block, public head, pending pool and wallet', async () => {
    for (const field of ['rpcNonces', 'walletNonces']) {
        for (const tag of field === 'rpcNonces' ? ['0x10', 'latest', 'pending'] : ['latest', 'pending']) {
            for (const nonce of ['0x2', '0x0', 'invalid', -1]) {
                const context = orphan();
                context.state[field] = { [tag]: nonce };

                await assert.rejects(context.withdraw(), /actividad|pendiente/);

                unchanged(context);
            }
        }
    }
});

test('withdrawal fails closed for mismatched networks, runtime, account or inconsistent token state', async () => {
    for (const change of [
        { rpcChain: '0x14a34' }, { chain: '0x14a34' }, { account: recipient }, { code: '0x6000' },
        { admin: 0n }, { decimals: 18n }, { paused: 1n }, { balance: 0n },
        { recipientBalance: 600000000n }, { minter: 2n }, { pauser: 2n },
    ]) {
        const context = orphan();
        Object.assign(context.state, change);

        await assert.rejects(context.withdraw());

        unchanged(context);
    }
});

test('a changed or invalid canonical block cannot authorize withdrawal', async () => {
    for (const block of [null, { number: '0x0', hash: otherHash }, { number: '0x10', hash: 'bad' }, { number: '0x10', hash: `0x${'0'.repeat(64)}` }]) {
        const context = orphan();
        const rpc = context.session.rpc;
        context.session.rpc = (method, params) => method === 'eth_getBlockByNumber' ? block : rpc(method, params);

        await assert.rejects(context.withdraw(), /bloque/);

        unchanged(context);
    }
    const context = orphan();
    context.state.beforeRpc = (method, params) => {
        if (method === 'eth_getBlockByNumber' && params[0] !== 'latest') context.state.canonicalBlock = { number: '0x10', hash };
    };
    await assert.rejects(context.withdraw(), /bloque/);
    unchanged(context);
});

test('connection and journal changes during read checks cannot retire a different request', async () => {
    for (const change of [
        context => context.session.invalidate(),
        context => { context.state.account = recipient; },
        context => { context.state.chain = '0x14a34'; },
        context => { context.state.rpcChain = '0x14a34'; },
        context => { context.session.save({ ...context.session.record(), amount: '26000000' }); },
        context => { context.session.save({ ...context.session.record(), id: 'another-request' }); },
    ]) {
        const context = orphan();
        context.state.beforeRpc = (method, params) => {
            if (method === 'eth_getBlockByNumber' && params[0] !== 'latest') change(context);
        };

        await assert.rejects(context.withdraw());

        assert.equal(context.session.record().state, 'signing');
        assert.equal(context.shared.storage.getItem(context.archiveKey), null);
        assert.equal(context.sends().length, 0);
    }
});

test('failed or unverified archive writes leave the original signing journal blocked', async () => {
    for (const behavior of ['throw', 'drop', 'corrupt']) {
        const context = orphan();
        const write = context.shared.storage.setItem;
        context.shared.storage.setItem = (key, value) => {
            if (key !== context.archiveKey) return write(key, value);
            if (behavior === 'throw') throw new Error('Storage full');
            if (behavior === 'corrupt') write(key, '{}');
        };

        await assert.rejects(context.withdraw(), /Storage full|historial/);

        assert.equal(context.shared.storage.getItem(context.session.storageKey), context.original);
        await assert.rejects(context.session.review('transfer', '25.000001', recipient), /solicitud pendiente/);
        assert.equal(context.sends().length, 0);
    }
});

test('a failed active write retains its archive and a checked retry finishes without rewriting it', async () => {
    const context = orphan();
    const write = context.shared.storage.setItem;
    context.shared.storage.setItem = (key, value) => {
        if (key === context.session.storageKey) throw new Error('Active write failed');
        return write(key, value);
    };

    await assert.rejects(context.withdraw(), /Active write failed/);

    assert.equal(context.shared.storage.getItem(context.session.storageKey), context.original);
    const archive = context.shared.storage.getItem(context.archiveKey);
    assert.deepEqual(JSON.parse(archive).record, JSON.parse(context.original));
    context.shared.storage.setItem = (key, value) => {
        assert.notEqual(key, context.archiveKey, 'the existing archive must stay unchanged');
        return write(key, value);
    };
    context.state.rpcNonces = { pending: '0x2' };
    await assert.rejects(context.withdraw(), /actividad|pendiente/);
    assert.equal(context.session.record().state, 'signing');
    context.state.rpcNonces = {};
    assert.equal((await context.withdraw()).state, 'withdrawn');
    assert.equal(context.shared.storage.getItem(context.archiveKey), archive);
    assert.equal(context.sends().length, 0);
});

test('an active write that does not persist cannot report a completed withdrawal', async () => {
    const context = orphan();
    const write = context.shared.storage.setItem;
    context.shared.storage.setItem = (key, value) => {
        if (key !== context.session.storageKey) write(key, value);
    };

    await assert.rejects(context.withdraw(), /guardar la retirada/);

    assert.equal(context.shared.storage.getItem(context.session.storageKey), context.original);
    assert.deepEqual(JSON.parse(context.shared.storage.getItem(context.archiveKey)).record, JSON.parse(context.original));
    assert.equal(context.sends().length, 0);
});

test('withdrawn records require their matching retained archive before a new operation is allowed', async () => {
    for (const mutate of [
        archive => ({ ...archive, record: { ...archive.record, amount: '1' } }),
        archive => ({ ...archive, withdrawal: { ...archive.withdrawal, confirmedUnsigned: false } }),
        () => null,
    ]) {
        const context = orphan();
        await context.withdraw();
        const archive = JSON.parse(context.shared.storage.getItem(context.archiveKey));
        context.shared.storage.setItem(context.archiveKey, JSON.stringify(mutate(archive)));

        await assert.rejects(context.session.review('transfer', '25.000001', recipient), /registro/);

        assert.equal(context.sends().length, 0);
    }
});

test('different chains preserve separate unsigned request archives', async () => {
    const shared = sharedState();
    const first = orphan(shared);
    const second = orphan(shared, {});

    await first.withdraw();

    assert.equal(second.session.record().state, 'signing');
    assert.equal(shared.storage.getItem(second.archiveKey), null);
    await second.withdraw();
    assert.notEqual(first.archiveKey, second.archiveKey);
    assert.equal(JSON.parse(shared.storage.getItem(first.archiveKey)).withdrawal.evidence.chainId, '0x2105');
    assert.equal(JSON.parse(shared.storage.getItem(second.archiveKey)).withdrawal.evidence.chainId, '0x14a34');
});
