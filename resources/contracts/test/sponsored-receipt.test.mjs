import { CONTRACT_ADDRESS, sponsoredFixture } from './mx-dollar-fixture.mjs';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { keccak_256 } from '@noble/hashes/sha3';

import { ADMIN_ADDRESS, CHAIN_ID } from '../web/deployment.mjs';
import { makeIssuanceTransaction } from '../web/issuance-contract.mjs';
import { validateSponsoredIssuanceReceipt } from '../web/sponsored-receipt.mjs';

const fixture = sponsoredFixture();
const otherAddress = '0x1111111111111111111111111111111111111111';
const otherHash = `0x${'ab'.repeat(32)}`;
const word = value => BigInt(value).toString(16).padStart(64, '0');
const topic = signature => `0x${Buffer.from(keccak_256(new TextEncoder().encode(signature))).toString('hex')}`;

function confirmed(kind = 'grant') {
    const value = structuredClone(fixture);
    const hash = value.transaction.hash;
    value.record = { state: 'pending', kind, nonce: '0x1', hash };
    value.walletHash = hash;
    if (kind === 'mint' || kind === 'transfer') {
        value.record.amount = kind === 'transfer' ? '500000000' : '1000000000';
        if (kind === 'transfer') value.record.recipient = otherAddress;
        const grant = makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, kind: 'grant', account: ADMIN_ADDRESS, chainId: CHAIN_ID }).data.slice(2);
        const mint = makeIssuanceTransaction({ contractAddress: CONTRACT_ADDRESS, ...value.record, account: ADMIN_ADDRESS, chainId: CHAIN_ID }).data.slice(2);
        value.transaction.input = value.transaction.input.replaceAll(grant, mint);
        const tokenLog = value.receipt.logs.find(log => log.address === CONTRACT_ADDRESS);
        tokenLog.topics = kind === 'transfer'
            ? [topic('Transfer(address,address,uint256)'), `0x${word(ADMIN_ADDRESS)}`, `0x${word(otherAddress)}`]
            : [topic('Transfer(address,address,uint256)'), `0x${word(0)}`, `0x${word(ADMIN_ADDRESS)}`];
        tokenLog.data = `0x${word(value.record.amount)}`;
        value.receipt.logs.at(-1).data = value.receipt.logs.at(-1).data.replaceAll(grant, mint);
    }
    return value;
}

function replaceInputWord(value, offset, replacement) {
    const start = 10 + offset * 2;
    value.transaction.input = value.transaction.input.slice(0, start) + word(replacement) + value.transaction.input.slice(start + 64);
}

function readInputWord(value, offset) {
    return Number(BigInt(`0x${value.transaction.input.slice(10 + offset * 2, 10 + (offset + 32) * 2)}`));
}

test('recognizes a synthetic confirmed MetaMask sponsored grant without confusing the relayer nonce with the admin nonce', () => {
    const value = confirmed();
    assert.notEqual(value.transaction.from.toLowerCase(), ADMIN_ADDRESS.toLowerCase());
    assert.notEqual(BigInt(value.transaction.nonce), BigInt(value.record.nonce));
    assert.equal(value.transaction.input.slice(0, 10), topic('redeemDelegations(bytes[],bytes32[],bytes[])').slice(0, 10));
    assert.equal(validateSponsoredIssuanceReceipt(value), 'confirmed');
});

test('also validates an exact sponsored mint with its amount, recipient, execution data and event', () => {
    assert.equal(validateSponsoredIssuanceReceipt(confirmed('mint')), 'confirmed');
});

test('validates a sponsored transfer of 500 MX$ without treating it as newly minted tokens', () => {
    const value = confirmed('transfer');
    assert.equal(value.record.amount, '500000000');
    assert.equal(value.record.recipient, otherAddress);
    assert.equal(validateSponsoredIssuanceReceipt(value), 'confirmed');
    const mintEvent = confirmed('transfer');
    mintEvent.receipt.logs[1].topics[1] = `0x${word(0)}`;
    assert.throws(() => validateSponsoredIssuanceReceipt(mintEvent));
});

test('a sponsored transfer rejects a changed recipient or amount even when its hash matches', () => {
    for (const change of [
        value => { value.record.recipient = '0x2222222222222222222222222222222222222222'; },
        value => { value.record.recipient = ADMIN_ADDRESS; },
        value => { value.record.amount = '500000001'; },
        value => { value.receipt.logs[1].topics[2] = `0x${word(ADMIN_ADDRESS)}`; },
        value => { value.receipt.logs[1].data = `0x${word(1)}`; },
        value => { value.record.kind = 'mint'; delete value.record.recipient; },
        value => { value.transaction.chainId = '0x2105'; },
    ]) {
        const value = confirmed('transfer');
        change(value);
        assert.throws(() => validateSponsoredIssuanceReceipt(value));
    }
});

test('requires an already-pending wallet-bound hash and never confirms arbitrary recovery hashes', () => {
    for (const walletHash of [undefined, null, '', otherHash, fixture.transaction.hash + '\n']) {
        assert.throws(() => validateSponsoredIssuanceReceipt({ contractAddress: CONTRACT_ADDRESS, ...confirmed(), walletHash }), /confirmación patrocinada/);
    }
    for (const state of ['signing', 'confirmed', 'failed', 'cancelled', undefined]) {
        const value = confirmed();
        value.record.state = state;
        assert.throws(() => validateSponsoredIssuanceReceipt(value));
    }
    const malformedHash = confirmed();
    malformedHash.walletHash = malformedHash.record.hash = malformedHash.transaction.hash = malformedHash.receipt.transactionHash = `0x${'a'.repeat(63)}\n`;
    assert.throws(() => validateSponsoredIssuanceReceipt(malformedHash));
    for (const field of ['record', 'receipt', 'transaction']) {
        assert.throws(() => validateSponsoredIssuanceReceipt({ contractAddress: CONTRACT_ADDRESS, ...confirmed(), [field]: null }));
        const value = confirmed();
        value[field][field === 'receipt' ? 'transactionHash' : 'hash'] = otherHash;
        assert.throws(() => validateSponsoredIssuanceReceipt(value));
    }
});

test('rejects another chain, unsuccessful or unmined results and inconsistent mined blocks', () => {
    for (const patch of [{ chainId: '0x1' }, { chainId: null }, { blockHash: otherHash }, { blockNumber: '0x1' }, { blockNumber: null }]) {
        const value = confirmed();
        Object.assign(value.transaction, patch);
        assert.throws(() => validateSponsoredIssuanceReceipt(value));
    }
    for (const patch of [{ status: '0x0' }, { status: null }, { blockHash: null }, { blockNumber: '0x0' }, { blockNumber: null }]) {
        const value = confirmed();
        Object.assign(value.receipt, patch);
        assert.throws(() => validateSponsoredIssuanceReceipt(value));
    }
});

test('requires the known manager, matching real sender and no ETH transfer', () => {
    for (const field of ['transaction', 'receipt']) {
        for (const patch of [{ from: otherAddress }, { to: CONTRACT_ADDRESS }, { to: null }]) {
            const value = confirmed();
            Object.assign(value[field], patch);
            assert.throws(() => validateSponsoredIssuanceReceipt(value));
        }
    }
    for (const amount of ['0x1', null, '0', 0]) {
        const value = confirmed();
        value.transaction.value = amount;
        assert.throws(() => validateSponsoredIssuanceReceipt(value));
    }
});

test('rejects noncanonical ABI arrays, unsafe offsets, extra calls, altered modes and trailing data', () => {
    const original = confirmed();
    const modeOffset = readInputWord(original, 32);
    const executionOffset = readInputWord(original, 64);
    const mutations = [
        [0, 128], [32, 96], [64, 96], [96, 2], [128, 64], [160, 1_000_000],
        [modeOffset, 2], [modeOffset + 32, 1], [executionOffset, 2], [executionOffset + 32, 64],
        [executionOffset + 64, 121],
    ];
    for (const [offset, replacement] of mutations) {
        const value = confirmed();
        replaceInputWord(value, offset, replacement);
        assert.throws(() => validateSponsoredIssuanceReceipt(value), `${offset}:${replacement}`);
    }
    for (const change of [input => input + '00'.repeat(32), input => input.slice(0, -2), input => input.replace('0xcef6d209', '0xdeadbeef')]) {
        const value = confirmed();
        value.transaction.input = change(value.transaction.input);
        assert.throws(() => validateSponsoredIssuanceReceipt(value));
    }
});

test('requires the single root delegation to belong to the administrator and match the full emitted delegation', () => {
    const permissionStart = 96 + 96;
    const tupleStart = permissionStart + 96;
    for (const [offset, replacement] of [
        [permissionStart, 64], [permissionStart + 32, 2], [permissionStart + 64, 64],
        [tupleStart, otherAddress], [tupleStart + 32, otherAddress], [tupleStart + 64, 0],
        [tupleStart + 96, 224], [tupleStart + 160, 0],
    ]) {
        const value = confirmed();
        replaceInputWord(value, offset, replacement);
        assert.throws(() => validateSponsoredIssuanceReceipt(value), `${offset}`);
    }
    const alteredDelegation = confirmed();
    const log = alteredDelegation.receipt.logs.at(-1);
    log.data = log.data.slice(0, -2) + '01';
    assert.throws(() => validateSponsoredIssuanceReceipt(alteredDelegation));
});

test('does not accept another execution target, value, selector, amount or mint recipient', () => {
    for (const kind of ['grant', 'mint', 'transfer']) {
        const original = confirmed(kind);
        const executionStart = readInputWord(original, 64) + 96;
        for (const byte of [0, 20, 52, 60, 119]) {
            const value = confirmed(kind);
            const at = 10 + (executionStart + byte) * 2;
            const replacement = value.transaction.input.slice(at, at + 2) === '01' ? '02' : '01';
            value.transaction.input = value.transaction.input.slice(0, at) + replacement + value.transaction.input.slice(at + 2);
            assert.throws(() => validateSponsoredIssuanceReceipt(value));
        }
    }
    const wrongAmount = confirmed('mint');
    wrongAmount.record.amount = '1000000001';
    assert.throws(() => validateSponsoredIssuanceReceipt(wrongAmount));
});

test('requires one exact token event and a matching redeemed delegation from the same transaction and block', () => {
    for (const kind of ['grant', 'mint', 'transfer']) {
        for (const index of [1, 2]) {
            for (const patch of [{ address: otherAddress }, { removed: true }, { transactionHash: otherHash },
                { blockHash: otherHash }, { blockNumber: '0x1' }, { topics: [] }, { data: '0x1234' }]) {
                const value = confirmed(kind);
                Object.assign(value.receipt.logs[index], patch);
                assert.throws(() => validateSponsoredIssuanceReceipt(value));
            }
            const duplicate = confirmed(kind);
            duplicate.receipt.logs.push(structuredClone(duplicate.receipt.logs[index]));
            assert.throws(() => validateSponsoredIssuanceReceipt(duplicate));
            for (let topicIndex = 0; topicIndex < confirmed(kind).receipt.logs[index].topics.length; topicIndex++) {
                const value = confirmed(kind);
                value.receipt.logs[index].topics[topicIndex] = otherHash;
                assert.throws(() => validateSponsoredIssuanceReceipt(value));
            }
        }
    }
});
