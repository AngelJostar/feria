import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { TreasurySession, treasuryStorageKey } from '../web/treasury-session.mjs';
import { TREASURY_OPERATIONS, makeTreasuryTransaction, validateTreasuryReceipt, validateSponsoredTreasuryReceipt } from '../web/treasury-contract.mjs';
import { CONTRACT_ADDRESS } from './mx-dollar-fixture.mjs';
import { artifact as sepoliaArtifact, directConfirmation, hash, otherHash, recipient, setup, sharedState, sponsoredConfirmation } from './treasury-fixtures.mjs';

const contractAddress = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';
const artifact = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
const options = { chainId: 8453, contractAddress, artifact };
const mainnet = (shared = sharedState()) => setup(shared, TreasurySession, options);

async function review(context, kind) {
    context.state.minter = kind === 'grant' ? 0n : 1n;
    context.state.pauser = kind === 'grant-pauser' ? 0n : 1n;
    context.state.paused = kind === 'unpause' ? 1n : 0n;
    return context.session.review(kind, ['mint', 'transfer', 'burn'].includes(kind) ? '25.5' : '', kind === 'transfer' ? recipient : undefined);
}

test('Mainnet admits its verified address independently from the legacy token on Sepolia', async () => {
    const context = mainnet();
    const state = await context.session.readState();
    assert.equal(state.supply, 1000000000n);
    assert.equal(state.balance, 500000000n);
    assert.equal(context.session.chainId, '0x2105');
    assert.equal(context.session.artifact.contractName, 'MXDollar');
    assert.equal(context.walletCalls.length, 0);
    assert.throws(() => setup(sharedState(), TreasurySession, { contractAddress }), /legado/);
    assert.throws(() => setup(sharedState(), TreasurySession, { ...options, artifact: sepoliaArtifact }), /Mainnet/);
    assert.throws(() => setup(sharedState(), TreasurySession, { artifact }), /contrato|archivo/i);
    for (const chainId of [1, 31337, '8453 ', '0x1', null]) {
        assert.throws(() => setup(sharedState(), TreasurySession, { ...options, chainId }), /red|Mainnet|legado/);
    }
});

test('Mainnet and Sepolia keep journals isolated even when the configured address is identical', async () => {
    const shared = sharedState();
    const sepolia = setup(shared);
    const main = setup(shared, TreasurySession, { ...options, contractAddress: CONTRACT_ADDRESS });
    await review(sepolia, 'transfer');
    await sepolia.session.send();
    const savedTestnet = shared.storage.getItem(sepolia.session.storageKey);
    assert.notEqual(main.session.storageKey, sepolia.session.storageKey);
    assert.equal(treasuryStorageKey(CONTRACT_ADDRESS, 8453), main.session.storageKey);
    assert.equal(main.session.record(), null);
    await review(main, 'mint');
    await main.session.send();
    assert.equal(shared.storage.getItem(sepolia.session.storageKey), savedTestnet);
    assert.equal(main.session.record().chainId, '0x2105');
    shared.storage.setItem(main.session.storageKey, savedTestnet);
    assert.throws(() => main.session.record(), /solicitud anterior/);
});

test('Mainnet review and send reject Sepolia RPC, wallet, runtime and changed account without signing', async () => {
    for (const change of [{ rpcChain: '0x14a34' }, { chain: '0x14a34' }, { code: sepoliaArtifact.deployedBytecode }, { account: recipient }]) {
        const context = mainnet();
        Object.assign(context.state, change);
        await assert.rejects(review(context, 'transfer'));
        assert.equal(context.session.record(), null);
        assert.equal(context.sends().length, 0);
    }
    const context = mainnet();
    await review(context, 'transfer');
    context.state.chain = '0x14a34';
    await assert.rejects(context.session.send(), /Base Mainnet/);
    assert.equal(context.sends().length, 0);
});

test('every Mainnet operation preserves its ABI, exact event and wallet-bound delegated confirmation', async () => {
    for (const kind of TREASURY_OPERATIONS) {
        for (const fixture of [directConfirmation(kind, options), sponsoredConfirmation(kind, options)]) {
            const context = mainnet();
            const prepared = await review(context, kind);
            assert.equal(context.sends().length, 0);
            context.state.sendResult = fixture.record.hash;
            await context.session.send();
            const expected = makeTreasuryTransaction({ ...prepared, account: context.state.account, chainId: '0x2105', contractAddress }, 8453);
            assert.deepEqual(context.sends()[0].params[0], { ...expected, nonce: '0x1' });
            assert.equal(expected.chainId, '0x2105');
            assert.equal(expected.value, '0x0');
            Object.assign(context.state, { receipt: fixture.receipt, transaction: fixture.transaction });
            assert.equal((await context.session.check()).state, 'confirmed');
            assert.equal(context.sends().length, 1);
            assert.ok(context.rpcCalls.some(call => call.method === 'eth_getBlockByNumber'));
        }
    }
});

test('Mainnet direct and delegated validators reject another network or altered amount, recipient and block linkage', () => {
    for (const [factory, validate] of [[directConfirmation, validateTreasuryReceipt], [sponsoredConfirmation, validateSponsoredTreasuryReceipt]]) {
        assert.equal(validate(factory('transfer', options)), 'confirmed');
        for (const change of [
            value => { value.transaction.chainId = '0x14a34'; },
            value => { value.record.amount = '25500001'; },
            value => { value.record.recipient = '0x2222222222222222222222222222222222222222'; },
            value => { value.transaction.blockHash = hash; },
            value => { value.receipt.logs.find(log => log.address === contractAddress).blockNumber = '0x1'; },
            value => { delete value.receipt.logs.find(log => log.address === contractAddress).transactionHash; },
        ]) {
            const fixture = factory('transfer', options);
            change(fixture);
            assert.throws(() => validate(fixture));
        }
    }
});

test('Mainnet confirmation never clears a journal for an orphaned block or changed deployed code', async () => {
    for (const change of [
        context => { context.state.canonicalBlock = { number: '0x10', hash }; },
        context => { context.state.canonicalBlock = { number: '0x11', hash: otherHash }; },
        context => { context.state.code = sepoliaArtifact.deployedBytecode; },
    ]) {
        const context = mainnet();
        await review(context, 'burn');
        await context.session.send();
        const fixture = directConfirmation('burn', options);
        Object.assign(context.state, { receipt: fixture.receipt, transaction: fixture.transaction });
        const before = context.shared.storage.getItem(context.session.storageKey);
        change(context);
        await assert.rejects(context.session.check(), /canónico|código/);
        assert.equal(context.shared.storage.getItem(context.session.storageKey), before);
        assert.equal(context.session.record().state, 'pending');
        assert.equal(context.sends().length, 1);
    }
});

test('Mainnet checks retain uncertain signing outcomes and reject unrelated delegated recovery', async () => {
    const context = mainnet();
    await review(context, 'mint');
    context.state.sendError = new Error('Lost wallet response');
    await assert.rejects(context.session.send(), /Lost wallet response/);
    const fixture = sponsoredConfirmation('mint', options);
    Object.assign(context.state, { receipt: fixture.receipt, transaction: fixture.transaction });
    await assert.rejects(context.session.recover(fixture.record.hash));
    assert.equal(context.session.record().state, 'signing');
    await assert.rejects(context.session.review('mint', '25.5'), /solicitud pendiente/);
    assert.equal(context.sends().length, 1);
});

test('Mainnet canonical checks cannot save after the wallet connection has been invalidated', async () => {
    const context = mainnet();
    await review(context, 'mint');
    await context.session.send();
    const fixture = directConfirmation('mint', options);
    Object.assign(context.state, { receipt: fixture.receipt, transaction: fixture.transaction });
    context.state.beforeRpc = method => { if (method === 'eth_getBlockByNumber') context.session.invalidate(); };
    await assert.rejects(context.session.check(), /conexión cambió/);
    assert.equal(context.session.record().state, 'pending');
});
