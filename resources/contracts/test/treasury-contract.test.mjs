import { CONTRACT_ADDRESS, sponsoredFixture } from './mx-dollar-fixture.mjs';
import assert from 'node:assert/strict';
import test from 'node:test';
import { ADMIN_ADDRESS, CHAIN_ID } from '../web/deployment.mjs';
import { PAUSER_ROLE, TREASURY_OPERATIONS, contractReadData, makeTreasuryTransaction,
    prepareTreasuryOperation, validateTreasuryReceipt, validateSponsoredTreasuryReceipt } from '../web/treasury-contract.mjs';
import { artifact, directConfirmation, operation, otherHash, recipient, sponsoredConfirmation, topic, word } from './treasury-fixtures.mjs';

test('treasury transactions use the compiled public ABI and zero ETH on Base Sepolia', () => {
    const expected = {
        grant: ['grantRole', ['bytes32', 'address'], topic('MINTER_ROLE').slice(2) + word(ADMIN_ADDRESS)],
        'grant-pauser': ['grantRole', ['bytes32', 'address'], topic('PAUSER_ROLE').slice(2) + word(ADMIN_ADDRESS)],
        mint: ['mint', ['address', 'uint256'], word(ADMIN_ADDRESS) + word(25500000)],
        transfer: ['transfer', ['address', 'uint256'], word(recipient) + word(25500000)],
        burn: ['burn', ['uint256'], word(25500000)],
        pause: ['pause', [], ''],
        unpause: ['unpause', [], ''],
    };
    for (const [kind, [name, inputs, argumentsData]] of Object.entries(expected)) {
        const transaction = makeTreasuryTransaction({ contractAddress: CONTRACT_ADDRESS, ...operation(kind), account: ADMIN_ADDRESS, chainId: CHAIN_ID });
        assert.deepEqual(transaction, { from: ADMIN_ADDRESS, to: CONTRACT_ADDRESS, chainId: CHAIN_ID, value: '0x0',
            data: topic(`${name}(${inputs.join(',')})`).slice(0, 10) + argumentsData });
        assert.ok(artifact.abi.some(entry => entry.type === 'function' && entry.name === name
            && entry.inputs.map(input => input.type).join(',') === inputs.join(',') && entry.stateMutability === 'nonpayable'));
    }
    assert.equal(PAUSER_ROLE, topic('PAUSER_ROLE'));
    assert.equal(contractReadData('pauser'), topic('hasRole(bytes32,address)').slice(0, 10) + PAUSER_ROLE.slice(2) + word(ADMIN_ADDRESS));
});

test('treasury never burns from another holder or grants roles to arbitrary accounts', () => {
    for (const kind of ['burn', 'mint', 'grant', 'grant-pauser', 'pause', 'unpause']) {
        assert.throws(() => makeTreasuryTransaction({ contractAddress: CONTRACT_ADDRESS, ...operation(kind), recipient, account: ADMIN_ADDRESS, chainId: CHAIN_ID }));
        assert.throws(() => prepareTreasuryOperation(kind, ['mint', 'burn'].includes(kind) ? '1' : '', recipient, CONTRACT_ADDRESS));
    }
    for (const kind of ['burnFrom', 'approve', 'transferFrom', 'grant-admin', 'revoke', 'change-admin', '__proto__']) {
        assert.throws(() => prepareTreasuryOperation(kind, '1', recipient, CONTRACT_ADDRESS));
    }
    for (const kind of TREASURY_OPERATIONS) {
        assert.throws(() => makeTreasuryTransaction({ contractAddress: CONTRACT_ADDRESS, ...operation(kind), account: recipient, chainId: CHAIN_ID }), /administradora/);
        assert.throws(() => makeTreasuryTransaction({ contractAddress: CONTRACT_ADDRESS, ...operation(kind), account: ADMIN_ADDRESS, chainId: '0x2105' }), /Base Sepolia/);
    }
});

test('quantities preserve six-decimal precision and reject ambiguous amounts before review', () => {
    for (const kind of ['mint', 'transfer', 'burn']) {
        const receiver = kind === 'transfer' ? recipient : undefined;
        assert.equal(prepareTreasuryOperation(kind, ' 123.000001 ', receiver, CONTRACT_ADDRESS).amount, '123000001');
        for (const amount of ['', '0', '-1', '1e6', '1,000', '1.0000001', 1, null, '9007199254740993.1234567']) {
            assert.throws(() => prepareTreasuryOperation(kind, amount, receiver, CONTRACT_ADDRESS));
        }
    }
    for (const kind of ['grant', 'grant-pauser', 'pause', 'unpause']) {
        assert.throws(() => prepareTreasuryOperation(kind, '1', undefined, CONTRACT_ADDRESS), /cantidad/);
    }
});

test('each treasury receipt confirms only its own exact event and transaction', () => {
    for (const kind of TREASURY_OPERATIONS) {
        assert.equal(validateTreasuryReceipt(directConfirmation(kind)), 'confirmed');
        for (const mutate of [
            value => { value.transaction.input = '0x'; },
            value => { value.transaction.nonce = '0x2'; },
            value => { value.receipt.logs[0].data = '0x1234'; },
            value => { value.receipt.logs[0].topics[0] = otherHash; },
            value => { value.receipt.logs[0].removed = true; },
            value => { value.receipt.logs.push(structuredClone(value.receipt.logs[0])); },
        ]) {
            const value = directConfirmation(kind);
            mutate(value);
            assert.throws(() => validateTreasuryReceipt(value));
        }
        const failed = directConfirmation(kind);
        failed.receipt.status = '0x0';
        failed.receipt.logs = [];
        assert.equal(validateTreasuryReceipt(failed), 'failed');
    }
});

test('burn and pause events bind the treasury debit and exact operator', () => {
    for (const change of [
        value => { value.receipt.logs[0].topics[1] = `0x${word(recipient)}`; },
        value => { value.receipt.logs[0].topics[2] = `0x${word(ADMIN_ADDRESS)}`; },
        value => { value.record.amount = '25500001'; },
    ]) {
        const value = directConfirmation('burn');
        change(value);
        assert.throws(() => validateTreasuryReceipt(value));
    }
    for (const kind of ['pause', 'unpause']) {
        const value = directConfirmation(kind);
        value.receipt.logs[0].data = `0x${word(recipient)}`;
        assert.throws(() => validateTreasuryReceipt(value));
    }
    const wrongRole = directConfirmation('grant-pauser');
    wrongRole.receipt.logs[0].topics[1] = topic('MINTER_ROLE');
    assert.throws(() => validateTreasuryReceipt(wrongRole));
});

test('sponsored treasury receipts keep strict wallet binding, single execution and exact events', () => {
    for (const kind of TREASURY_OPERATIONS) {
        assert.equal(validateSponsoredTreasuryReceipt(sponsoredConfirmation(kind)), 'confirmed');
        for (const mutate of [
            value => { value.walletHash = otherHash; },
            value => { value.record.state = 'signing'; },
            value => { value.transaction.chainId = '0x2105'; },
            value => { value.transaction.input += '00'.repeat(32); },
            value => { value.transaction.to = CONTRACT_ADDRESS; },
            value => { value.transaction.value = '0x1'; },
            value => { value.receipt.logs.find(log => log.address === CONTRACT_ADDRESS).data = '0x1234'; },
            value => { value.receipt.logs.at(-1).data += '00'; },
        ]) {
            const value = sponsoredConfirmation(kind);
            mutate(value);
            assert.throws(() => validateSponsoredTreasuryReceipt(value));
        }
    }
});
