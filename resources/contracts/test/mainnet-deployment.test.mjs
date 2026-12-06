import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { ADMIN_ADDRESS, CHAIN_ID, formatEth, makeDeploymentTransaction, validateArtifact, validateDeploymentReceipt } from '../web/mainnet-deployment.mjs';

const artifact = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url), 'utf8'));
const otherAddress = '0x1111111111111111111111111111111111111111';
const contractAddress = '0x2222222222222222222222222222222222222222';
const transactionHash = `0x${'ab'.repeat(32)}`;

function confirmedDeployment() {
    const request = makeDeploymentTransaction(artifact, ADMIN_ADDRESS, CHAIN_ID);
    return {
        transaction: { hash: transactionHash, from: request.from, to: null, chainId: request.chainId, input: request.data, value: request.value },
        receipt: { transactionHash, from: ADMIN_ADDRESS, to: null, status: '0x1', contractAddress },
    };
}

test('creates only the compiled MX$ contract with the exact administrator constructor word and no ETH value', () => {
    assert.equal(validateArtifact(artifact), artifact);
    const request = makeDeploymentTransaction(artifact, ADMIN_ADDRESS.toLowerCase(), CHAIN_ID);
    assert.deepEqual(Object.keys(request).sort(), ['chainId', 'data', 'from', 'value']);
    assert.equal(request.from, ADMIN_ADDRESS);
    assert.equal(request.chainId, '0x2105');
    assert.equal(request.value, '0x0');
    assert.equal(request.data.slice(0, -64), artifact.bytecode);
    assert.equal(request.data.slice(-64), '00000000000000000000000051b2f492dd67862b6a206e71c0b787feea4cb933');
});

test('rejects Sepolia, another network and malformed network identifiers', () => {
    for (const chainId of ['0x14a34', '0x1', '0xaa36a7', '84532', 84532, null, '', '0x14a34<script>']) {
        assert.throws(() => makeDeploymentTransaction(artifact, ADMIN_ADDRESS, chainId), /Base Mainnet/);
    }
});

test('rejects a different or malformed account even on the correct network', () => {
    for (const account of [otherAddress, `${ADMIN_ADDRESS} `, null, '', '0x51b2']) {
        assert.throws(() => makeDeploymentTransaction(artifact, account, CHAIN_ID), /cuenta administradora/);
    }
});

test('rejects another artifact identity and invalid or oversized creation bytecode', () => {
    for (const patch of [{ contractName: 'Other' }, { sourceName: 'test/MXDollar.sol' }]) {
        assert.throws(() => validateArtifact({ ...artifact, ...patch }), /no corresponde/);
    }
    for (const bytecode of ['0x', '0x0', '0xzz', '0x12<script>', '0x12\n', `0x${'00'.repeat(49_121)}`, null]) {
        assert.throws(() => validateArtifact({ ...artifact, bytecode }), /código de creación/);
    }
});

test('rejects changed constructors and pending library links', () => {
    const constructor = artifact.abi.find(item => item.type === 'constructor');
    for (const abi of [[], null, [constructor, constructor], [{ ...constructor, stateMutability: 'payable' }], [{ ...constructor, inputs: [] }], [{ ...constructor, inputs: [{ name: 'initialAdmin', type: 'uint256' }] }]]) {
        assert.throws(() => validateArtifact({ ...artifact, abi }), /constructor/);
    }
    for (const linkReferences of [null, [], { library: {} }]) {
        assert.throws(() => validateArtifact({ ...artifact, linkReferences }), /bibliotecas/);
    }
    assert.throws(() => validateArtifact({ ...artifact, deployedLinkReferences: { library: {} } }), /bibliotecas/);
    assert.throws(() => validateArtifact({ ...artifact, immutableReferences: { cap: [{ start: 10, length: 32 }] } }), /bibliotecas/);
    assert.throws(() => validateArtifact({ ...artifact, abi: [...artifact.abi, { type: 'function', name: 'cap', inputs: [] }] }), /tope económico/);
});

test('requires valid runtime bytecode for comparing the published contract', () => {
    for (const deployedBytecode of [undefined, null, '0x', '0x0', '0xzz', '0x12<script>', '0x12\n', `0x${'00'.repeat(24_577)}`]) {
        assert.throws(() => validateArtifact({ ...artifact, deployedBytecode }), /código publicado esperado/);
    }
});

test('formats wei exactly including one wei, faucet amounts and values beyond safe JavaScript integers', () => {
    assert.equal(formatEth(0n), '0');
    assert.equal(formatEth(1n), '0.000000000000000001');
    assert.equal(formatEth('0x5af3107a4000'), '0.0001');
    assert.equal(formatEth('1000000000000000000'), '1');
    assert.equal(formatEth(1234567890123456789123456789n), '1234567890.123456789123456789');
    for (const amount of [-1n, 1000000000000000001, '1.2', '1e18', '', null, ' 1']) {
        assert.throws(() => formatEth(amount), /saldo/);
    }
});

test('returns the address only for a successful exact deployment', () => {
    const { receipt, transaction } = confirmedDeployment();
    assert.equal(validateDeploymentReceipt(receipt, transaction, artifact), contractAddress);
});

test('does not treat a pending, failed or unrelated receipt as a successful deployment', () => {
    const { receipt, transaction } = confirmedDeployment();
    for (const invalidReceipt of [null, { ...receipt, status: '0x0' }, { ...receipt, status: undefined }]) {
        assert.throws(() => validateDeploymentReceipt(invalidReceipt, transaction, artifact), /confirmación exitosa/);
    }
    assert.throws(() => validateDeploymentReceipt({ ...receipt, transactionHash: `0x${'cd'.repeat(32)}` }, transaction, artifact), /transacción consultada/);
    assert.throws(() => validateDeploymentReceipt(receipt, { ...transaction, hash: 'invalid' }, artifact), /transacción consultada/);
});

test('rejects receipts or transactions from another account and normal transfers', () => {
    const { receipt, transaction } = confirmedDeployment();
    for (const patch of [{ from: otherAddress }, { to: contractAddress }, { to: undefined }]) {
        assert.throws(() => validateDeploymentReceipt({ ...receipt, ...patch }, transaction, artifact), /creación de contrato/);
        assert.throws(() => validateDeploymentReceipt(receipt, { ...transaction, ...patch }, artifact), /creación de contrato/);
    }
});

test('rejects another network, changed creation data, wrong constructor and nonzero ETH value', () => {
    const { receipt, transaction } = confirmedDeployment();
    assert.throws(() => validateDeploymentReceipt(receipt, { ...transaction, chainId: '0x14a34' }, artifact), /Base Mainnet/);
    for (const patch of [{ input: '0x6000' }, { input: artifact.bytecode + otherAddress.slice(2).padStart(64, '0') }, { value: '0x1' }, { value: undefined }]) {
        assert.throws(() => validateDeploymentReceipt(receipt, { ...transaction, ...patch }, artifact), /contrato y administrador/);
    }
});

test('rejects absent, malformed or zero contract addresses', () => {
    const { receipt, transaction } = confirmedDeployment();
    for (const contractAddress of [null, '', '0xabc', `0x${'0'.repeat(40)}`]) {
        assert.throws(() => validateDeploymentReceipt({ ...receipt, contractAddress }, transaction, artifact), /dirección de contrato válida/);
    }
});
