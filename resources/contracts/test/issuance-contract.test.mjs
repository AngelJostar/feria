import { CONTRACT_ADDRESS, sponsoredFixture } from './mx-dollar-fixture.mjs';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { keccak_256 } from '@noble/hashes/sha3';

import { ADMIN_ADDRESS, CHAIN_ID } from '../web/deployment.mjs';
import {
    MINTER_ROLE, contractReadData, formatMxDollarAmount,
    makeIssuanceTransaction, parseMxDollarAmount, validateCancellationReceipt, validateIssuanceReceipt,
} from '../web/issuance-contract.mjs';

const artifact = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json', import.meta.url), 'utf8'));
const otherAddress = '0x1111111111111111111111111111111111111111';
const transactionHash = `0x${'ab'.repeat(32)}`;
const otherHash = `0x${'cd'.repeat(32)}`;
const addressWord = ADMIN_ADDRESS.slice(2).toLowerCase().padStart(64, '0');
const maxUint256 = (1n << 256n) - 1n;
const hash = signature => `0x${Buffer.from(keccak_256(new TextEncoder().encode(signature))).toString('hex')}`;
const selector = signature => hash(signature).slice(0, 10);

function confirmation(kind = 'mint') {
    const record = { kind, ...(kind !== 'grant' ? { amount: '1234567890' } : {}),
        ...(kind === 'transfer' ? { recipient: otherAddress } : {}), hash: transactionHash, nonce: '0x2', state: 'pending' };
    const request = makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...record, account: ADMIN_ADDRESS, chainId: CHAIN_ID });
    const grant = kind === 'grant';
    return {
        contractAddress: CONTRACT_ADDRESS, record,
        transaction: {
            hash: transactionHash, nonce: record.nonce, from: ADMIN_ADDRESS, to: CONTRACT_ADDRESS, chainId: CHAIN_ID, input: request.data, value: '0x0',
        },
        receipt: {
            transactionHash, from: ADMIN_ADDRESS, to: CONTRACT_ADDRESS, status: '0x1',
            logs: [{
                address: CONTRACT_ADDRESS, transactionHash, removed: false,
                topics: grant
                    ? [hash('RoleGranted(bytes32,address,address)'), MINTER_ROLE, `0x${addressWord}`, `0x${addressWord}`]
                    : kind === 'transfer'
                        ? [hash('Transfer(address,address,uint256)'), `0x${addressWord}`, `0x${otherAddress.slice(2).padStart(64, '0')}`]
                    : [hash('Transfer(address,address,uint256)'), `0x${'0'.repeat(64)}`, `0x${addressWord}`],
                data: grant ? '0x' : `0x${BigInt(record.amount).toString(16).padStart(64, '0')}`,
            }],
        },
    };
}

test('encodes only the fixed administrator, deployed MX$ contract and verified ABI functions', () => {
    assert.equal(MINTER_ROLE, hash('MINTER_ROLE'));
    const calls = {
        admin: ['defaultAdmin()', ''], decimals: ['decimals()', ''], supply: ['totalSupply()', ''],
        balance: ['balanceOf(address)', addressWord],
        minter: ['hasRole(bytes32,address)', MINTER_ROLE.slice(2) + addressWord], paused: ['paused()', ''],
    };
    for (const [kind, [signature, argumentsHex]] of Object.entries(calls)) {
        const name = signature.split('(')[0];
        const abiFunction = artifact.abi.find(item => item.type === 'function' && item.name === name);
        assert.ok(abiFunction, name);
        assert.equal(`${name}(${abiFunction.inputs.map(input => input.type).join(',')})`, signature);
        assert.equal(contractReadData(kind), selector(signature) + argumentsHex);
    }
    for (const kind of ['mint', 'grantRole', '__proto__', 'toString', null, {}]) {
        assert.throws(() => contractReadData(kind), /consulta/);
    }
});

test('parses six-decimal quantities exactly without floating point rounding', () => {
    for (const [text, expected] of [
        ['0.000001', 1n], ['0.1', 100_000n], ['1', 1_000_000n], ['1.234567', 1_234_567n],
        ['1000.000000', 1_000_000_000n], ['9007199254740993.123456', 9007199254740993123456n],
    ]) {
        assert.equal(parseMxDollarAmount(text), expected);
    }
    const maximum = formatMxDollarAmount(maxUint256);
    assert.equal(parseMxDollarAmount(maximum), maxUint256);
});

test('rejects zero, signs, exponents, ambiguous separators, excess precision and uint256 overflow', () => {
    for (const amount of [
        '', '0', '0.000000', '-1', '+1', '1e3', '1,000', '1,5', '01', '00.1', '.1', '1.',
        '1.0000001', '0.0000001', ' 1', '1 ', '1\n', '1\t', '0x1', 1, null, undefined,
        '9'.repeat(80), `${(maxUint256 + 1n) / 1_000_000n}.${((maxUint256 + 1n) % 1_000_000n).toString().padStart(6, '0')}`,
    ]) {
        assert.throws(() => parseMxDollarAmount(amount), /cantidad/);
    }
});

test('formats RPC and stored integer quantities without losing small fractions or large values', () => {
    assert.equal(formatMxDollarAmount(0n), '0');
    assert.equal(formatMxDollarAmount('0x1'), '0.000001');
    assert.equal(formatMxDollarAmount('1000000'), '1');
    assert.equal(formatMxDollarAmount('1234567890'), '1234.56789');
    assert.equal(formatMxDollarAmount(9007199254740993123456n), '9007199254740993.123456');
    for (const value of [-1n, maxUint256 + 1n, '0x', '', '1e6', '1.2', '1\n', ' 1', null, 1234]) {
        assert.throws(() => formatMxDollarAmount(value), /saldo/);
    }
});

test('makes only a zero-value role assignment or a mint to the same administrator', () => {
    const common = { account: ADMIN_ADDRESS.toLowerCase(), chainId: CHAIN_ID };
    const grant = makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...common, kind: 'grant' });
    assert.deepEqual(grant, {
        from: ADMIN_ADDRESS, to: CONTRACT_ADDRESS, chainId: CHAIN_ID, value: '0x0',
        data: selector('grantRole(bytes32,address)') + MINTER_ROLE.slice(2) + addressWord,
    });
    const mint = makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...common, kind: 'mint', amount: '1' });
    assert.equal(mint.data, selector('mint(address,uint256)') + addressWord + '1'.padStart(64, '0'));
    assert.equal(mint.value, '0x0');
    assert.equal(mint.to, CONTRACT_ADDRESS);
    assert.equal(makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...common, kind: 'mint', amount: maxUint256.toString() }).data.slice(-64), 'f'.repeat(64));
    for (const signature of ['grantRole(bytes32,address)', 'mint(address,uint256)']) {
        assert.ok(artifact.abi.some(item => item.type === 'function'
            && `${item.name}(${item.inputs.map(input => input.type).join(',')})` === signature
            && item.stateMutability === 'nonpayable'));
    }
});

test('cannot switch issuer, network, operation or units through transaction parameters', () => {
    const valid = { kind: 'mint', amount: '1', account: ADMIN_ADDRESS, chainId: CHAIN_ID };
    for (const account of [otherAddress, null, '', ADMIN_ADDRESS + '\n']) {
        assert.throws(() => makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...valid, account }), /cuenta administradora/);
    }
    for (const chainId of ['0x1', '0x2105', '0xaa36a7', '84532', 84532, null, CHAIN_ID + '\n']) {
        assert.throws(() => makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...valid, chainId }), /Base Sepolia/);
    }
    for (const amount of ['0', '-1', '01', '1.2', '1e6', '0x1', '1\n', 1n, 1, null, undefined, (maxUint256 + 1n).toString()]) {
        assert.throws(() => makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...valid, amount }), /cantidad/);
    }
    for (const patch of [{ kind: 'transferFrom' }, { kind: 'grant' }, { kind: 'grant', amount: '0' }]) {
        assert.throws(() => makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...valid, ...patch }), /operación/);
    }
});

test('confirms exact mint, transfer and role transactions with their expected events', () => {
    for (const kind of ['mint', 'grant', 'transfer']) {
        assert.equal(validateIssuanceReceipt(confirmation(kind)), 'confirmed');
    }
});

test('encodes a transfer of 500 MX$ to the reviewed recipient with no ETH value', () => {
    const request = makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, kind: 'transfer', amount: '500000000', recipient: otherAddress,
        account: ADMIN_ADDRESS, chainId: CHAIN_ID });
    assert.deepEqual(request, {
        from: ADMIN_ADDRESS, to: CONTRACT_ADDRESS, chainId: CHAIN_ID, value: '0x0',
        data: selector('transfer(address,uint256)') + otherAddress.slice(2).padStart(64, '0') + (500_000_000n).toString(16).padStart(64, '0'),
    });
    assert.ok(artifact.abi.some(item => item.type === 'function' && item.name === 'transfer'
        && item.inputs.map(input => input.type).join(',') === 'address,uint256' && item.stateMutability === 'nonpayable'));
});

test('transfer rejects missing, malformed, zero, sender and token-contract recipients', () => {
    const valid = { kind: 'transfer', amount: '500000000', recipient: otherAddress, account: ADMIN_ADDRESS, chainId: CHAIN_ID };
    for (const recipient of [undefined, null, '', {}, 1, '0x1234', `0x${'0'.repeat(40)}`, ADMIN_ADDRESS,
        ADMIN_ADDRESS.toLowerCase(), CONTRACT_ADDRESS.toUpperCase(), otherAddress + '\n', ' ' + otherAddress,
        otherAddress + '<script>', `0x${'g'.repeat(40)}`]) {
        assert.throws(() => makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...valid, recipient }), /destinatario/);
    }
    for (const amount of ['0', '-1', '1e6', '0.5', 500000000, (maxUint256 + 1n).toString()]) {
        assert.throws(() => makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...valid, amount }), /cantidad/);
    }
    assert.throws(() => makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...valid, account: otherAddress }), /administradora/);
    assert.throws(() => makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...valid, chainId: '0x2105' }), /Base Sepolia/);
    for (const kind of ['grant', 'mint']) {
        assert.throws(() => makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...valid, kind, amount: kind === 'grant' ? undefined : '1' }), /operación/);
    }
});

test('a transfer confirmation binds the recorded recipient, amount and debit source', () => {
    for (const change of [
        value => { value.record.recipient = '0x2222222222222222222222222222222222222222'; },
        value => { value.record.amount = '1234567891'; },
        value => { value.transaction.input = confirmation('mint').transaction.input; },
        value => { value.receipt.logs[0].topics[1] = `0x${'0'.repeat(64)}`; },
        value => { value.receipt.logs[0].topics[2] = `0x${addressWord}`; },
        value => { value.receipt.logs[0].data = '0x' + '1'.padStart(64, '0'); },
        value => { value.transaction.chainId = '0x1'; },
        value => { value.transaction.nonce = '0x3'; },
    ]) {
        const value = confirmation('transfer');
        change(value);
        assert.throws(() => validateIssuanceReceipt(value));
    }
    const reverted = confirmation('transfer');
    reverted.receipt.status = '0x0';
    reverted.receipt.logs = [];
    assert.equal(validateIssuanceReceipt(reverted), 'failed');
});

test('returns failed only for a reverted transaction matching the recorded request', () => {
    const value = confirmation();
    value.receipt.status = '0x0';
    value.receipt.logs = [];
    assert.equal(validateIssuanceReceipt(value), 'failed');
    value.transaction.input = '0x';
    assert.throws(() => validateIssuanceReceipt(value), /operación cambia/);
});

test('rejects missing or changed hashes, chain, nonce and unconfirmed status', () => {
    for (const field of ['record', 'receipt', 'transaction']) {
        assert.throws(() => validateIssuanceReceipt({ contractAddress: CONTRACT_ADDRESS, ...confirmation(), [field]: null }), /confirmación/);
    }
    for (const field of ['record', 'receipt', 'transaction']) {
        for (const hashValue of [otherHash, undefined, 'bad', transactionHash + '\n']) {
            const value = confirmation();
            value[field][field === 'receipt' ? 'transactionHash' : 'hash'] = hashValue;
            assert.throws(() => validateIssuanceReceipt(value), /confirmación/);
        }
    }
    for (const field of ['record', 'transaction']) {
        for (const nonce of ['0x1', undefined, '2', 2, '0x2\n', '0x']) {
            const value = confirmation();
            value[field].nonce = nonce;
            assert.throws(() => validateIssuanceReceipt(value), /número de operación/);
        }
    }
    for (const chainId of [undefined, null, '0x1', '0x2105', CHAIN_ID + '\n']) {
        const value = confirmation();
        value.transaction.chainId = chainId;
        assert.throws(() => validateIssuanceReceipt(value), /Base Sepolia/);
    }
    for (const status of [undefined, '0x2', '0x01', 1]) {
        const value = confirmation();
        value.receipt.status = status;
        assert.throws(() => validateIssuanceReceipt(value), /confirmación/);
    }
});

test('rejects wrong contract, sender, recipient, permission, amount or nonzero ETH value', () => {
    for (const field of ['receipt', 'transaction']) {
        for (const key of ['from', 'to']) {
            const value = confirmation();
            value[field][key] = otherAddress;
            assert.throws(() => validateIssuanceReceipt(value), /contrato MX\$/);
        }
    }
    for (const value of ['0x1', null, '0', '0x0\n']) {
        const fixture = confirmation();
        fixture.transaction.value = value;
        assert.throws(() => validateIssuanceReceipt(fixture), /operación cambia/);
    }
    for (const kind of ['mint', 'grant']) {
        const value = confirmation(kind);
        value.transaction.input = value.transaction.input.slice(0, -1) + (value.transaction.input.endsWith('1') ? '2' : '1');
        assert.throws(() => validateIssuanceReceipt(value), /operación cambia/);
    }
    const changedAmount = confirmation();
    changedAmount.record.amount = '1234567891';
    assert.throws(() => validateIssuanceReceipt(changedAmount), /operación cambia/);
});

test('requires an exact event from this contract and does not accept removed or unrelated logs', () => {
    for (const kind of ['mint', 'grant']) {
        for (const logs of [undefined, null, [], [{}]]) {
            const value = confirmation(kind);
            value.receipt.logs = logs;
            assert.throws(() => validateIssuanceReceipt(value), /evento/);
        }
        for (const patch of [
            { address: otherAddress }, { removed: true }, { transactionHash: otherHash },
            { data: '0x1234' }, { topics: [] }, { topics: null },
        ]) {
            const value = confirmation(kind);
            Object.assign(value.receipt.logs[0], patch);
            assert.throws(() => validateIssuanceReceipt(value), /evento/);
        }
        const duplicate = confirmation(kind);
        duplicate.receipt.logs.push(structuredClone(duplicate.receipt.logs[0]));
        assert.throws(() => validateIssuanceReceipt(duplicate), /evento/);
        const topicCount = confirmation(kind).receipt.logs[0].topics.length;
        for (let index = 0; index < topicCount; index++) {
            const value = confirmation(kind);
            value.receipt.logs[0].topics[index] = otherHash;
            assert.throws(() => validateIssuanceReceipt(value), /evento/);
        }
    }
});

function cancellation() {
    const value = confirmation();
    Object.assign(value.transaction, { to: ADMIN_ADDRESS, input: '0x', blockNumber: '0x1234' });
    Object.assign(value.receipt, { to: ADMIN_ADDRESS, logs: [], blockNumber: '0x1234' });
    return value;
}

test('accepts only a confirmed empty self-transfer replacing the recorded nonce as a cancellation', () => {
    assert.equal(validateCancellationReceipt(cancellation()), 'cancelled');
    const normalized = cancellation();
    normalized.transaction.from = ADMIN_ADDRESS.toLowerCase();
    normalized.transaction.to = ADMIN_ADDRESS.toLowerCase();
    normalized.transaction.nonce = '0x02';
    assert.equal(validateCancellationReceipt(normalized), 'cancelled');
});

test('rejects cancellation receipts that are pending, reverted, unrelated or on another chain', () => {
    for (const field of ['record', 'receipt', 'transaction']) {
        assert.throws(() => validateCancellationReceipt({ ...cancellation(), [field]: null }), /cancelación/);
        for (const hashValue of [otherHash, undefined, 'invalid', transactionHash + '\n']) {
            const value = cancellation();
            value[field][field === 'receipt' ? 'transactionHash' : 'hash'] = hashValue;
            assert.throws(() => validateCancellationReceipt(value), /cancelación/);
        }
    }
    for (const status of [undefined, '0x0', '0x2', '0x01', 1]) {
        const value = cancellation();
        value.receipt.status = status;
        assert.throws(() => validateCancellationReceipt(value), /cancelación/);
    }
    for (const chainId of [undefined, null, '0x1', '0x2105', CHAIN_ID + '\n']) {
        const value = cancellation();
        value.transaction.chainId = chainId;
        assert.throws(() => validateCancellationReceipt(value), /Base Sepolia/);
    }
    for (const field of ['record', 'transaction']) {
        for (const nonce of [undefined, null, 2, '2', '0x1', '0x2\n']) {
            const value = cancellation();
            value[field].nonce = nonce;
            assert.throws(() => validateCancellationReceipt(value), /número de operación/);
        }
    }
});

test('does not label an arbitrary replacement transaction or contract call as cancelled', () => {
    for (const field of ['receipt', 'transaction']) {
        for (const key of ['from', 'to']) {
            for (const address of [otherAddress, null, undefined]) {
                const value = cancellation();
                value[field][key] = address;
                assert.throws(() => validateCancellationReceipt(value), /hacia sí misma/);
            }
        }
    }
    for (const amount of ['0x1', undefined, null, 0, '0', '0x0\n']) {
        const value = cancellation();
        value.transaction.value = amount;
        assert.throws(() => validateCancellationReceipt(value), /valor cero/);
    }
    for (const input of [confirmation().transaction.input, '0x00', '', null, undefined, '0x\n']) {
        const value = cancellation();
        value.transaction.input = input;
        assert.throws(() => validateCancellationReceipt(value), /sin instrucciones/);
    }
    for (const logs of [undefined, null, {}, [{}], confirmation().receipt.logs]) {
        const value = cancellation();
        value.receipt.logs = logs;
        assert.throws(() => validateCancellationReceipt(value), /eventos/);
    }
});

test('requires matching mined block numbers for a cancellation', () => {
    for (const field of ['receipt', 'transaction']) {
        for (const blockNumber of [undefined, null, '0x0', '0x1235', '4660', 4660, '0x1234\n']) {
            const value = cancellation();
            value[field].blockNumber = blockNumber;
            assert.throws(() => validateCancellationReceipt(value), /bloque de confirmación/);
        }
    }
});
