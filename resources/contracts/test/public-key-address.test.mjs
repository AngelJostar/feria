import assert from 'node:assert/strict';
import test from 'node:test';
import { publicKeyAddress } from '../scripts/public-key-address.mjs';

const generator = '0479be667ef9dcbbac55a06295ce870b07029bfcdb2dce28d959f2815b16f81798'
    + '483ada7726a3c4655da4fbfc0e1108a8fd17b448a68554199c47d08ffb10d4b8';

test('derives the known Ethereum address of the secp256k1 generator with Keccak', () => {
    assert.equal(publicKeyAddress(generator), '0x7e5f4552091a69125d5dfcb7b8c2659029395bdf');
    assert.equal(publicKeyAddress(`0x${generator.toUpperCase()}`), '0x7e5f4552091a69125d5dfcb7b8c2659029395bdf');
});

test('rejects private keys, malformed lengths and points outside the curve', () => {
    for (const value of ['1'.padStart(64, '0'), generator.slice(2), `${generator}00`, `04${'00'.repeat(64)}`, null, '04' + 'z'.repeat(128)]) {
        assert.throws(() => publicKeyAddress(value));
    }
});
