import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { ADMIN_ADDRESS, CHAIN_ID, DEPLOYMENT_STORAGE_KEY, makeDeploymentTransaction } from '../web/deployment.mjs';
import { resolveDeploymentConfig, validateDeploymentConfig } from '../web/deployment-config.mjs';
import { CONTRACT_ADDRESS, LEGACY_CONTRACT_ADDRESS } from './mx-dollar-fixture.mjs';

const artifact = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json', import.meta.url)));
const empty = { chainId: 84532, contractAddress: null, deploymentBlock: null };
const configured = { chainId: 84532, contractAddress: CONTRACT_ADDRESS, deploymentBlock: 16 };
const hash = `0x${'ab'.repeat(32)}`;

function fixture() {
    const values = new Map();
    const calls = [];
    const state = {
        chain: CHAIN_ID, code: artifact.deployedBytecode,
        receipt: { transactionHash: hash, status: '0x1', from: ADMIN_ADDRESS, to: null, contractAddress: CONTRACT_ADDRESS, blockNumber: '0x10' },
        transaction: { hash, from: ADMIN_ADDRESS, to: null, chainId: CHAIN_ID, value: '0x0',
            input: makeDeploymentTransaction(artifact, ADMIN_ADDRESS, CHAIN_ID).data },
    };
    values.set(DEPLOYMENT_STORAGE_KEY, JSON.stringify({ state: 'confirmed', hash, contractAddress: CONTRACT_ADDRESS }));
    const context = {
        config: empty, artifact, storage: { getItem: key => values.get(key) ?? null },
        rpc: async (method, params) => {
            calls.push({ method, params });
            return ({ eth_chainId: state.chain, eth_getTransactionReceipt: state.receipt, eth_getTransactionByHash: state.transaction, eth_getCode: state.code })[method];
        },
    };
    return { values, calls, state, context };
}

test('deployment configuration is unset by default and accepts only explicit complete Base Sepolia configuration', () => {
    assert.deepEqual(validateDeploymentConfig(empty), empty);
    assert.deepEqual(validateDeploymentConfig(configured), configured);
    for (const patch of [{ chainId: 8453 }, { chainId: '84532' }, { contractAddress: LEGACY_CONTRACT_ADDRESS },
        { contractAddress: ADMIN_ADDRESS }, { contractAddress: `0x${'0'.repeat(40)}` }, { contractAddress: undefined },
        { deploymentBlock: null }, { deploymentBlock: 0 }, { deploymentBlock: 1.5 }, { deploymentBlock: Number.MAX_SAFE_INTEGER + 1 }]) {
        assert.throws(() => validateDeploymentConfig({ ...configured, ...patch }));
    }
});

test('explicit new contract configuration does not consume the deployment journal', async () => {
    const { context, calls } = fixture();
    context.config = configured;
    context.storage.getItem = () => { throw new Error('Unexpected journal read'); };
    assert.deepEqual(await resolveDeploymentConfig(context), configured);
    assert.equal(calls.length, 0);
});

test('a verified new MX$ deployment resolves its actual contract and mined block', async () => {
    const { context, calls } = fixture();
    assert.deepEqual(await resolveDeploymentConfig(context), configured);
    assert.deepEqual(calls.at(-1), { method: 'eth_getCode', params: [CONTRACT_ADDRESS, '0x10'] });
});

test('legacy deployments and unconfirmed journals never provide a new MX$ contract', async () => {
    const { context, calls, values } = fixture();
    const historicalKey = `feria.mxnt.deployment.${CHAIN_ID}.${ADMIN_ADDRESS.toLowerCase()}`;
    const historical = JSON.stringify({ state: 'confirmed', hash, contractAddress: LEGACY_CONTRACT_ADDRESS });
    values.clear();
    values.set(historicalKey, historical);
    await assert.rejects(resolveDeploymentConfig(context), /Primero despliega/);
    assert.equal(values.get(historicalKey), historical);
    assert.equal(calls.length, 0);
    for (const state of ['pending', 'signing', null]) {
        values.set(DEPLOYMENT_STORAGE_KEY, JSON.stringify({ state, hash, contractAddress: CONTRACT_ADDRESS }));
        await assert.rejects(resolveDeploymentConfig(context), /no está confirmado/);
    }
});

test('a copied or forged deployment cannot bypass network, exact transaction, address, runtime or block verification', async () => {
    for (const change of [
        f => { f.state.chain = '0x2105'; },
        f => { f.state.receipt.status = '0x0'; },
        f => { f.state.receipt.transactionHash = `0x${'cd'.repeat(32)}`; },
        f => { f.state.transaction.from = CONTRACT_ADDRESS; },
        f => { f.state.transaction.input = '0x1234'; },
        f => { f.state.receipt.contractAddress = LEGACY_CONTRACT_ADDRESS; },
        f => { f.state.receipt.blockNumber = '0x0'; },
        f => { f.state.receipt.blockNumber = '0x20000000000000'; },
        f => { f.state.code = '0x1234'; },
    ]) {
        const value = fixture();
        change(value);
        await assert.rejects(resolveDeploymentConfig(value.context));
    }
});
