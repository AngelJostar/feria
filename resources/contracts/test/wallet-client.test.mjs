import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { CHAIN_ID } from '../web/deployment.mjs';
import { WalletClient, WalletClientError } from '../web/wallet-client.mjs';
import { CONTRACT_ADDRESS, LEGACY_CONTRACT_ADDRESS } from './mx-dollar-fixture.mjs';

const artifact = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json', import.meta.url)));
const mainnetArtifact = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url)));
const mainnetConfig = { chainId: 8453, contractAddress: LEGACY_CONTRACT_ADDRESS, deploymentBlock: 16 };
const account = '0x1111111111111111111111111111111111111111';
const otherAccount = '0x2222222222222222222222222222222222222222';
const config = { chainId: 84532, contractAddress: CONTRACT_ADDRESS, deploymentBlock: 16 };
const word = value => `0x${BigInt(value).toString(16).padStart(64, '0')}`;
const symbol = `0x${'20'.padStart(64, '0')}${'3'.padStart(64, '0')}${'4d5824'.padEnd(64, '0')}`;
const deferred = () => { let resolve; const promise = new Promise(done => { resolve = done; }); return { promise, resolve }; };
const errorCode = code => error => error instanceof WalletClientError && error.code === code;

function setup({ networkConfig = config, compiled = artifact } = {}) {
    const chainHex = `0x${networkConfig.chainId.toString(16)}`;
    const state = { accounts: [account], walletChain: chainHex, rpcChain: chainHex,
        runtime: compiled.deployedBytecode, decimals: word(6), symbol, balance: word(12345678901234567890n),
        block: 16, blockResult: null, watchResult: true, walletError: null, beforeWallet: null, beforeRpc: null };
    const walletCalls = [], rpcCalls = [], changes = [];
    const blocks = new Map();
    const provider = Object.assign(new EventEmitter(), { request: async request => {
        walletCalls.push(request);
        await state.beforeWallet?.(request);
        if (state.walletError) throw state.walletError;
        switch (request.method) {
            case 'eth_requestAccounts': case 'eth_accounts': return state.accounts;
            case 'eth_chainId': return state.walletChain;
            case 'wallet_switchEthereumChain':
                assert.deepEqual(request.params, [{ chainId: chainHex }]);
                state.walletChain = chainHex;
                provider.emit('chainChanged', chainHex);
                return null;
            case 'wallet_watchAsset': return state.watchResult;
            default: throw new Error(`Forbidden wallet method ${request.method}`);
        }
    } });
    const rpc = async (method, params = []) => {
        rpcCalls.push({ method, params });
        await state.beforeRpc?.(method, params);
        switch (method) {
            case 'eth_chainId': return state.rpcChain;
            case 'eth_blockNumber': {
                const block = state.blockResult ?? `0x${(++state.block).toString(16)}`;
                blocks.set(block, { balance: state.balance });
                return block;
            }
            case 'eth_getCode':
                assert.equal(params[0], networkConfig.contractAddress);
                assert.ok(blocks.has(params[1]));
                return state.runtime;
            case 'eth_call': {
                assert.equal(params[0].to, networkConfig.contractAddress);
                assert.ok(blocks.has(params[1]));
                if (params[0].data === '0x313ce567') return state.decimals;
                if (params[0].data === '0x95d89b41') return state.symbol;
                assert.match(params[0].data, /^0x70a082310{24}[a-f0-9]{40}$/);
                return blocks.get(params[1]).balance;
            }
            default: throw new Error(`Forbidden RPC method ${method}`);
        }
    };
    const client = new WalletClient({ provider, rpc, artifact: compiled, config: networkConfig, onChange: change => changes.push(change) });
    return { client, provider, rpc, state, walletCalls, rpcCalls, changes };
}

test('construction and disconnected refresh never prompt for accounts or perform blockchain writes', async () => {
    const { client, walletCalls, rpcCalls } = setup();
    assert.equal(client.connected, false);
    assert.equal(client.state, null);
    await assert.rejects(client.refresh(), errorCode('NOT_CONNECTED'));
    assert.equal(walletCalls.length, 0);
    assert.equal(rpcCalls.length, 0);
});

test('explicit connection reads any holder with exact precision and pins runtime and metadata to the balance block', async () => {
    const { client, walletCalls, rpcCalls } = setup();
    const state = await client.connect();
    assert.equal(state.account, account);
    assert.equal(state.balance, '12345678901234.56789');
    assert.equal(state.balanceUnits, '12345678901234567890');
    assert.equal(state.symbol, 'MX$');
    assert.equal(state.decimals, 6);
    assert.equal(state.chainId, 84532);
    assert.equal(state.contractAddress, CONTRACT_ADDRESS);
    assert.ok(Object.isFrozen(state));
    assert.equal(walletCalls.filter(call => call.method === 'eth_requestAccounts').length, 1);
    assert.ok(walletCalls.every(call => ['eth_requestAccounts', 'eth_accounts', 'eth_chainId'].includes(call.method)));
    const reads = rpcCalls.filter(call => ['eth_call', 'eth_getCode'].includes(call.method));
    assert.equal(reads.length, 4);
    assert.ok(reads.every(call => call.params[1] === state.blockNumber));
    assert.ok(reads.some(call => call.params[0]?.data === `0x70a08231${account.slice(2).padStart(64, '0')}`));
});

test('an empty balance is valid and never requires ETH or an issuer role', async () => {
    const { client, state } = setup();
    state.balance = word(0);
    assert.equal((await client.connect()).balance, '0');
});

test('missing, legacy, wrong-chain and incomplete deployment configuration cannot create a client', () => {
    const { provider, rpc, walletCalls } = setup();
    for (const value of [null, { ...config, contractAddress: null }, { ...config, contractAddress: LEGACY_CONTRACT_ADDRESS },
        { ...config, contractAddress: `${CONTRACT_ADDRESS}\n` }, { ...config, chainId: 1 }, { ...config, deploymentBlock: null }]) {
        assert.throws(() => new WalletClient({ provider, rpc, artifact, config: value }), errorCode('CONTRACT_UNAVAILABLE'));
    }
    assert.throws(() => new WalletClient({ provider, rpc, config, artifact: { ...artifact, contractName: 'MXNTTestnet' } }), errorCode('CONTRACT_MISMATCH'));
    assert.throws(() => new WalletClient({ provider, rpc, config: mainnetConfig, artifact }), errorCode('CONTRACT_MISMATCH'));
    assert.throws(() => new WalletClient({ provider, rpc, config, artifact: mainnetArtifact }), errorCode('CONTRACT_MISMATCH'));
    assert.equal(walletCalls.length, 0);
});

test('Mainnet reads and imports the confirmed token on chain 8453 even when its hex address matches legacy Sepolia', async () => {
    const { client, walletCalls, rpcCalls } = setup({ networkConfig: mainnetConfig, compiled: mainnetArtifact });
    const state = await client.connect();
    assert.equal(state.chainId, 8453);
    assert.equal(state.contractAddress, LEGACY_CONTRACT_ADDRESS);
    assert.equal(state.balance, '12345678901234.56789');
    assert.ok(rpcCalls.filter(call => ['eth_call', 'eth_getCode'].includes(call.method))
        .every(call => call.params[1] === state.blockNumber));
    const imported = await client.watchAsset();
    assert.deepEqual(imported.asset, { address: LEGACY_CONTRACT_ADDRESS, chainId: 8453, symbol: 'MX$', decimals: 6 });
    assert.equal(await client.switchNetwork(), 8453);
    assert.deepEqual(walletCalls.find(call => call.method === 'wallet_switchEthereumChain').params, [{ chainId: '0x2105' }]);
    assert.ok(walletCalls.every(call => ['eth_requestAccounts', 'eth_accounts', 'eth_chainId', 'wallet_watchAsset', 'wallet_switchEthereumChain'].includes(call.method)));
});

test('Mainnet refuses Sepolia wallet or RPC and cannot display the testnet runtime as a real balance', async () => {
    for (const patch of [{ walletChain: CHAIN_ID }, { rpcChain: CHAIN_ID }, { runtime: artifact.deployedBytecode }]) {
        const { client, state } = setup({ networkConfig: mainnetConfig, compiled: mainnetArtifact });
        Object.assign(state, patch);
        await assert.rejects(client.connect(), errorCode(patch.runtime ? 'CONTRACT_MISMATCH' : 'WRONG_CHAIN'));
        assert.equal(client.state, null);
    }
});

test('connection rejection leaves no account or stale balance and does not retry', async () => {
    const { client, state, walletCalls } = setup();
    state.walletError = { code: 4001, message: 'Private provider detail' };
    await assert.rejects(client.connect(), errorCode('WALLET_REJECTED'));
    assert.equal(client.account, null);
    assert.equal(client.state, null);
    assert.equal(walletCalls.length, 1);
});

test('malformed and zero wallet addresses are rejected before any RPC query', async () => {
    for (const accounts of [null, [], '0x1234', [null], ['0x1234'], [`${account}\n`], [`0x${'0'.repeat(40)}`], [word(1)]]) {
        const { client, state, rpcCalls } = setup();
        state.accounts = accounts;
        await assert.rejects(client.connect(), errorCode('INVALID_RESPONSE'));
        assert.equal(rpcCalls.length, 0);
    }
});

test('wallet and RPC chain must both be Base Sepolia', async () => {
    for (const key of ['walletChain', 'rpcChain']) {
        for (const chain of ['0x2105', '0x1', '84532', 84532, null, `${CHAIN_ID}\n`]) {
            const { client, state } = setup();
            state[key] = chain;
            await assert.rejects(client.connect(), errorCode('WRONG_CHAIN'));
            assert.equal(client.state, null);
        }
    }
});

test('network switching is explicit and only requests Base Sepolia', async () => {
    const { client, state, walletCalls } = setup();
    state.walletChain = '0x2105';
    assert.equal(await client.switchNetwork(), 84532);
    assert.deepEqual(walletCalls[0], { method: 'wallet_switchEthereumChain', params: [{ chainId: CHAIN_ID }] });
    assert.equal(client.account, null);
    assert.equal(client.state, null);
    assert.ok(walletCalls.every(call => ['wallet_switchEthereumChain', 'eth_chainId'].includes(call.method)));
});

test('changed runtime, decimals or symbol is never displayed as MX$', async () => {
    for (const patch of [{ runtime: '0x1234' }, { runtime: null }, { decimals: word(18) }, { decimals: '0x6' },
        { decimals: `${word(6)}\n` }, { symbol: 'MX$' }, { symbol: symbol.replace('4d5824', '4d584e') }]) {
        const { client, state } = setup();
        Object.assign(state, patch);
        await assert.rejects(client.connect(), errorCode('CONTRACT_MISMATCH'));
        assert.equal(client.state, null);
    }
});

test('malformed uint256 balances and invalid block numbers are rejected', async () => {
    for (const balance of [null, 1000, '-1', '0x', '0x1', `0x${'f'.repeat(65)}`, `${word(1)}\n`]) {
        const { client, state } = setup();
        state.balance = balance;
        await assert.rejects(client.connect(), errorCode('INVALID_RESPONSE'));
    }
    for (const blockResult of ['0x0', '0xf', '17', 17, '0x', '0x11\n']) {
        const { client, state } = setup();
        state.blockResult = blockResult;
        await assert.rejects(client.connect(), errorCode('INVALID_RESPONSE'));
    }
});

test('RPC failure removes a previously displayed balance without presenting zero', async () => {
    const { client, state } = setup();
    await client.connect();
    state.beforeRpc = () => { throw new Error('upstream response'); };
    await assert.rejects(client.refresh(), errorCode('RPC_ERROR'));
    assert.equal(client.state, null);
});

for (const event of ['accountsChanged', 'chainChanged', 'disconnect']) {
    test(`${event} clears account and balance and discards an in-flight read`, async () => {
        const { client, state, provider } = setup();
        await client.connect();
        const started = deferred(), gate = deferred();
        state.beforeRpc = async method => {
            if (method === 'eth_getCode') { started.resolve(); await gate.promise; }
        };
        const pending = client.refresh();
        await started.promise;
        provider.emit(event, event === 'accountsChanged' ? [otherAccount] : '0x2105');
        assert.equal(client.account, null);
        assert.equal(client.state, null);
        gate.resolve();
        await assert.rejects(pending, errorCode('STALE_OPERATION'));
        assert.equal(client.state, null);
    });
}

test('a silently changed account is rechecked and invalidates the displayed identity', async () => {
    const { client, state } = setup();
    await client.connect();
    state.accounts = [otherAccount];
    await assert.rejects(client.refresh(), errorCode('ACCOUNT_CHANGED'));
    assert.equal(client.account, null);
    assert.equal(client.state, null);
});

test('silent loss of account access removes the previous identity as well as its balance', async () => {
    for (const accounts of [[], null, ['0x1234']]) {
        const { client, state } = setup();
        await client.connect();
        state.accounts = accounts;
        await assert.rejects(client.refresh(), error => ['NOT_CONNECTED', 'ACCOUNT_CHANGED'].includes(error.code));
        assert.equal(client.connected, false);
        assert.equal(client.state, null);
    }
});

test('an older balance response cannot overwrite a newer completed refresh', async () => {
    const { client, state } = setup();
    await client.connect();
    const started = deferred(), gate = deferred();
    let held = false;
    state.beforeRpc = async method => {
        if (method === 'eth_getCode' && !held) { held = true; started.resolve(); await gate.promise; }
    };
    state.balance = word(1000000);
    const older = client.refresh();
    await started.promise;
    state.balance = word(2000000);
    assert.equal((await client.refresh()).balance, '2');
    gate.resolve();
    await assert.rejects(older, errorCode('STALE_OPERATION'));
    assert.equal(client.state.balance, '2');
});

test('an accounts event during first authorization is accepted only after the returned account is rechecked', async () => {
    const { client, state, provider } = setup();
    state.beforeWallet = request => { if (request.method === 'eth_requestAccounts') provider.emit('accountsChanged', [account]); };
    assert.equal((await client.connect()).account, account);
});

test('disconnecting during an account prompt prevents its late result from reconnecting', async () => {
    const { client, state } = setup();
    const started = deferred(), gate = deferred();
    state.beforeWallet = async request => { if (request.method === 'eth_requestAccounts') { started.resolve(); await gate.promise; } };
    const pending = client.connect();
    await started.promise;
    client.disconnect();
    gate.resolve();
    await assert.rejects(pending, errorCode('STALE_OPERATION'));
    assert.equal(client.connected, false);
});

test('watchAsset only suggests the verified configured token after explicit action', async () => {
    const { client, walletCalls } = setup();
    await client.connect();
    assert.equal(walletCalls.some(call => call.method === 'wallet_watchAsset'), false);
    const result = await client.watchAsset();
    assert.deepEqual(result, { supported: true, requested: true,
        asset: { address: CONTRACT_ADDRESS, chainId: 84532, symbol: 'MX$', decimals: 6 } });
    assert.deepEqual(walletCalls.at(-1), { method: 'wallet_watchAsset', params: {
        type: 'ERC20', options: { address: CONTRACT_ADDRESS, symbol: 'MX$', decimals: 6 },
    } });
    assert.ok(walletCalls.every(call => ['eth_requestAccounts', 'eth_accounts', 'eth_chainId', 'wallet_watchAsset'].includes(call.method)));
});

test('unsupported import returns token metadata while rejection is not presented as success', async () => {
    for (const error of [
        { message: 'Unsupported method: wallet_watchAsset' },
        { code: 4100, message: 'Requested method not supported' },
        { code: 4100, message: 'Unsupported method' },
        { code: 4100, message: 'Method wallet_watchAsset is not supported' },
        { code: 4200 }, { code: -32601 }, { code: 4001 },
    ]) {
        const { client, state } = setup();
        await client.connect();
        state.beforeWallet = request => { if (request.method === 'wallet_watchAsset') throw error; };
        if (error.code === 4001) await assert.rejects(client.watchAsset(), errorCode('WALLET_REJECTED'));
        else assert.deepEqual(await client.watchAsset(), { supported: false, requested: false,
            asset: { address: CONTRACT_ADDRESS, chainId: 84532, symbol: 'MX$', decimals: 6 } });
    }
});

test('watchAsset authorization or unrelated errors do not claim that token requests are unsupported', async () => {
    for (const error of [{ code: 4100, message: 'Unauthorized' }, { code: 4100 },
        { message: 'Unauthorized' }, { message: 'Unsupported method: eth_sendTransaction' }]) {
        const { client, state } = setup();
        await client.connect();
        state.beforeWallet = request => { if (request.method === 'wallet_watchAsset') throw error; };

        await assert.rejects(client.watchAsset(), errorCode('WALLET_ERROR'));

        assert.equal(client.account, account);
        assert.equal(client.state.balance, '12345678901234.56789');
    }
});

test('authorization errors outside watchAsset never become unsupported token requests', async () => {
    for (const method of ['eth_requestAccounts', 'eth_accounts', 'wallet_switchEthereumChain']) {
        const { client, state, walletCalls } = setup();
        if (method !== 'eth_requestAccounts') await client.connect();
        state.beforeWallet = request => {
            if (request.method === method) throw { code: 4100, message: 'Unauthorized' };
        };

        const action = method === 'eth_requestAccounts' ? client.connect()
            : method === 'eth_accounts' ? client.watchAsset() : client.switchNetwork();

        await assert.rejects(action, errorCode('WALLET_ERROR'));
        assert.equal(walletCalls.some(call => call.method === 'wallet_watchAsset'), false);
    }
});

test('a declined import is reported as unrequested and malformed acknowledgements are rejected', async () => {
    const { client, state } = setup();
    await client.connect();
    state.watchResult = false;
    assert.equal((await client.watchAsset()).requested, false);
    for (const result of [null, undefined, 'true', 1, {}]) {
        state.watchResult = result;
        await assert.rejects(client.watchAsset(), errorCode('INVALID_RESPONSE'));
    }
});

test('watchAsset rechecks account immediately before import and never proceeds with a changed identity', async () => {
    const { client, state, walletCalls } = setup();
    await client.connect();
    let reads = 0;
    state.beforeWallet = request => { if (request.method === 'eth_accounts' && ++reads === 3) state.accounts = [otherAccount]; };
    await assert.rejects(client.watchAsset(), errorCode('ACCOUNT_CHANGED'));
    assert.equal(walletCalls.some(call => call.method === 'wallet_watchAsset'), false);
    assert.equal(client.account, null);
    assert.equal(client.state, null);
});

test('a late watchAsset response cannot claim success after the wallet changes network', async () => {
    const { client, state, provider } = setup();
    await client.connect();
    const started = deferred(), gate = deferred();
    state.beforeWallet = async request => { if (request.method === 'wallet_watchAsset') { started.resolve(); await gate.promise; } };
    const pending = client.watchAsset();
    await started.promise;
    provider.emit('chainChanged', '0x2105');
    gate.resolve();
    await assert.rejects(pending, errorCode('STALE_OPERATION'));
    assert.equal(client.state, null);
});

test('destroy removes provider listeners and prevents future connection or reads', async () => {
    const { client, provider } = setup();
    await client.connect();
    client.destroy();
    for (const event of ['accountsChanged', 'chainChanged', 'disconnect']) assert.equal(provider.listenerCount(event), 0);
    await assert.rejects(client.connect(), errorCode('NOT_CONNECTED'));
    await assert.rejects(client.refresh(), errorCode('NOT_CONNECTED'));
});
