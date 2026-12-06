import { CONTRACT_ADDRESS, sponsoredFixture } from './mx-dollar-fixture.mjs';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { keccak_256 } from '@noble/hashes/sha3';
import { ADMIN_ADDRESS, CHAIN_ID } from '../web/deployment.mjs';
import { contractReadData, makeTreasuryTransaction } from '../web/treasury-contract.mjs';
import { TreasurySession } from '../web/treasury-session.mjs';

export const artifact = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json', import.meta.url), 'utf8'));
const sponsoredGrant = sponsoredFixture();
export const recipient = '0x1111111111111111111111111111111111111111';
export const hash = `0x${'ab'.repeat(32)}`;
export const otherHash = `0x${'cd'.repeat(32)}`;
export const word = value => BigInt(value).toString(16).padStart(64, '0');
export const topic = signature => `0x${Buffer.from(keccak_256(new TextEncoder().encode(signature))).toString('hex')}`;

export function expectedEvent(record) {
    if (['grant', 'grant-pauser'].includes(record.kind)) {
        return {
            topics: [topic('RoleGranted(bytes32,address,address)'), topic(record.kind === 'grant' ? 'MINTER_ROLE' : 'PAUSER_ROLE'), `0x${word(ADMIN_ADDRESS)}`, `0x${word(ADMIN_ADDRESS)}`],
            data: '0x',
        };
    }
    if (['pause', 'unpause'].includes(record.kind)) {
        return { topics: [topic(record.kind === 'pause' ? 'Paused(address)' : 'Unpaused(address)')], data: `0x${word(ADMIN_ADDRESS)}` };
    }
    return {
        topics: [topic('Transfer(address,address,uint256)'), `0x${word(record.kind === 'mint' ? 0 : ADMIN_ADDRESS)}`,
            `0x${word(record.kind === 'burn' ? 0 : record.kind === 'transfer' ? record.recipient : ADMIN_ADDRESS)}`],
        data: `0x${word(record.amount)}`,
    };
}

export function operation(kind) {
    return {
        kind,
        ...(['mint', 'burn', 'transfer'].includes(kind) ? { amount: '25500000' } : {}),
        ...(kind === 'transfer' ? { recipient } : {}),
    };
}

export function directConfirmation(kind, options = {}) {
    const contractAddress = options.contractAddress ?? CONTRACT_ADDRESS;
    const chainId = options.chainId === 8453 ? '0x2105' : options.chainId ?? CHAIN_ID;
    const record = { ...operation(kind), state: 'pending', nonce: '0x1', hash, walletHash: hash };
    const transaction = { ...makeTreasuryTransaction({ contractAddress, ...record, account: ADMIN_ADDRESS, chainId }, chainId),
        hash, nonce: '0x1', blockNumber: '0x10', blockHash: otherHash };
    transaction.input = transaction.data;
    const receipt = {
        transactionHash: hash, status: '0x1', from: ADMIN_ADDRESS, to: contractAddress, blockNumber: '0x10', blockHash: otherHash,
        logs: [{ address: contractAddress, ...expectedEvent(record), transactionHash: hash, blockHash: otherHash, blockNumber: '0x10', removed: false }],
    };
    return { contractAddress, record, receipt, transaction, expectedChainId: chainId };
}

export function sponsoredConfirmation(kind, options = {}) {
    const contractAddress = options.contractAddress ?? CONTRACT_ADDRESS;
    const chainId = options.chainId === 8453 ? '0x2105' : options.chainId ?? CHAIN_ID;
    const value = structuredClone(sponsoredGrant);
    value.expectedChainId = chainId;
    value.contractAddress = contractAddress;
    value.transaction.chainId = chainId;
    value.record = { ...operation(kind), state: 'pending', nonce: '0x1', hash: value.transaction.hash };
    value.walletHash = value.record.hash;
    const source = value.transaction.input.slice(10);
    const permissionLength = Number(BigInt(`0x${source.slice(160 * 2, 192 * 2)}`));
    const permission = source.slice(192 * 2, (192 + permissionLength) * 2);
    const bytesArray = hex => word(1) + word(32) + word(hex.length / 2) + hex.padEnd(Math.ceil(hex.length / 64) * 64, '0');
    const permissionArray = bytesArray(permission);
    const modes = word(1) + word(0);
    const call = makeTreasuryTransaction({ contractAddress, ...value.record, account: ADMIN_ADDRESS, chainId }, chainId).data.slice(2);
    const execution = contractAddress.slice(2) + word(0) + call;
    value.transaction.input = '0xcef6d209' + word(96) + word(96 + permissionArray.length / 2)
        + word(96 + permissionArray.length / 2 + modes.length / 2) + permissionArray + modes + bytesArray(execution);
    Object.assign(value.receipt.logs.find(log => log.address === CONTRACT_ADDRESS), expectedEvent(value.record), { address: contractAddress });
    return value;
}

export function sharedState() {
    const values = new Map();
    let locked = false;
    return {
        storage: { getItem: key => values.get(key) ?? null, setItem: (key, value) => values.set(key, value) },
        withLock: async callback => {
            if (locked) throw new Error('Hay una solicitud abierta en otra pestaña.');
            locked = true;
            try { return await callback(); } finally { locked = false; }
        },
    };
}

export function setup(shared = sharedState(), Session = TreasurySession, options = {}) {
    const contractAddress = options.contractAddress ?? CONTRACT_ADDRESS;
    const chainId = options.chainId === 8453 ? '0x2105' : options.chainId ?? CHAIN_ID;
    const selectedArtifact = options.artifact ?? artifact;
    const state = {
        account: ADMIN_ADDRESS, chain: chainId, rpcChain: chainId, code: selectedArtifact.deployedBytecode,
        admin: BigInt(ADMIN_ADDRESS), decimals: 6n, supply: 1000_000000n, balance: 500_000000n,
        minter: 1n, pauser: 1n, paused: 0n, ethBalance: '0x18da6273c780f', nonce: 1, recipientBalance: 0n,
        receipt: null, transaction: null, sendError: null, sendResult: hash, beforeWallet: null, beforeRpc: null,
    };
    const walletCalls = [];
    const rpcCalls = [];
    const reads = new Map(['admin', 'decimals', 'supply', 'balance', 'minter', 'pauser', 'paused'].map(kind => [contractReadData(kind), kind]));
    const wallet = {
        request: async request => {
            walletCalls.push(request);
            await state.beforeWallet?.(request);
            switch (request.method) {
                case 'eth_accounts': return [state.account];
                case 'eth_chainId': return state.chain;
                case 'eth_estimateGas': return '0x10000';
                case 'eth_getTransactionCount': return state.walletNonces?.[request.params[1]] ?? state.nonce;
                case 'eth_sendTransaction':
                    if (state.sendError) throw state.sendError;
                    return state.sendResult;
                default: throw new Error(`Unexpected wallet request ${request.method}`);
            }
        },
    };
    const rpc = async (method, params = []) => {
        rpcCalls.push({ method, params });
        await state.beforeRpc?.(method, params);
        switch (method) {
            case 'eth_chainId': return state.rpcChain;
            case 'eth_blockNumber': return '0x10';
            case 'eth_getCode': return state.code;
            case 'eth_getBalance': return state.ethBalance;
            case 'eth_getTransactionCount': return state.rpcNonces?.[params[1]] ?? `0x${BigInt(state.nonce).toString(16)}`;
            case 'eth_call': {
                assert.equal(params[0].to, contractAddress.toLowerCase());
                if (params[0].data === `0x70a08231${word(recipient)}`) return `0x${word(state.recipientBalance)}`;
                const kind = reads.get(params[0].data);
                assert.ok(kind, 'only known read calls are allowed');
                return `0x${word(state[kind])}`;
            }
            case 'eth_getTransactionReceipt': return state.receipt;
            case 'eth_getTransactionByHash': return state.transaction;
            case 'eth_getBlockByNumber': return state.canonicalBlock ?? { number: state.receipt?.blockNumber ?? '0x10', hash: state.receipt?.blockHash ?? otherHash };
            default: throw new Error(`Unexpected public RPC request ${method}`);
        }
    };
    const session = new Session({ contractAddress, chainId, rpc, wallet: () => wallet, artifact: selectedArtifact, ...shared });
    return { session, state, shared, rpcCalls, walletCalls, sends: () => walletCalls.filter(call => call.method === 'eth_sendTransaction') };
}
