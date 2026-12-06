import { ADMIN_ADDRESS, CHAIN_ID } from './deployment.mjs';

export const MINTER_ROLE = '0x9f2df0fed2c77648de5860a4cc508cd0818c85b8b8a1ab4ceeef8d981c8956a6';
export const PAUSER_ROLE = '0x65d7a28e3265b37a6474929f336521b332c1681b933f6cb9f3376673440d862a';

const maxUint256 = (1n << 256n) - 1n;
const unit = 1_000_000n;
const addressWord = ADMIN_ADDRESS.slice(2).toLowerCase().padStart(64, '0');
const roleGrantedTopic = '0x2f8788117e7eff1d82e926ec794901d17c78024a50270940304540a733656f0d';
const transferTopic = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
const pausedTopic = '0x62e78cea01bee320cd4e420270b5ea74000d11b0c9f74754ebdbfc544b05a258';
const unpausedTopic = '0x5db9ee0a495bf2e6ff9c91a7834c1ba4fdd244a5e8aa4e537bd38aeae4b073aa';
const readData = Object.freeze({
    admin: '0x84ef8ffc',
    decimals: '0x313ce567',
    supply: '0x18160ddd',
    balance: `0x70a08231${addressWord}`,
    minter: `0x91d14854${MINTER_ROLE.slice(2)}${addressWord}`,
    pauser: `0x91d14854${PAUSER_ROLE.slice(2)}${addressWord}`,
    paused: '0x5c975abb',
});

function isQuantity(value) {
    return typeof value === 'string' && value.length >= 3 && value.length <= 66
        && value.trim() === value && /^0x[0-9a-f]+$/i.test(value);
}

function sameAddress(address, expected) {
    return typeof address === 'string' && address.length === 42
        && /^0x[0-9a-f]{40}$/i.test(address) && address.toLowerCase() === expected.toLowerCase();
}

function sameHash(hash, expected) {
    return typeof hash === 'string' && hash.length === 66
        && /^0x[0-9a-f]{64}$/i.test(hash) && hash.toLowerCase() === expected.toLowerCase();
}

export function issuanceNetwork(chainId = CHAIN_ID) {
    if (![8453, 84532, '8453', '84532', '0x2105', '0x14a34'].includes(chainId)) {
        throw new Error('La red de MX$ no está admitida.');
    }
    return BigInt(chainId) === 8453n
        ? { chainId: '0x2105', label: 'Base Mainnet', testnet: false }
        : { chainId: CHAIN_ID, label: 'Base Sepolia', testnet: true };
}

export function validateContractAddress(address, expectedChainId = CHAIN_ID) {
    const network = issuanceNetwork(expectedChainId);
    if (typeof address !== 'string' || !/^0x[0-9a-f]{40}$/i.test(address) || address.length !== 42
        || /^0x0{40}$/i.test(address) || sameAddress(address, ADMIN_ADDRESS)) {
        throw new Error('Configura una dirección válida para el nuevo contrato MX$ antes de operar.');
    }
    if (network.testnet && address.toLowerCase() === '0x467f85f4210b285f27a00f82a6d7d4f88770656d') {
        throw new Error('El contrato anterior pertenece al token legado; no es el contrato MX$.');
    }
    return address.toLowerCase();
}

function assertChain(chainId, expectedChainId = CHAIN_ID) {
    const network = issuanceNetwork(expectedChainId);
    if (!isQuantity(chainId) || BigInt(chainId) !== BigInt(network.chainId)) {
        throw new Error(`Selecciona ${network.label} (${BigInt(network.chainId)}) en MetaMask.`);
    }
}

function baseUnits(amount) {
    if (typeof amount !== 'string' || amount.length > 78 || !/^[1-9][0-9]*$/.test(amount)
        || amount.trim() !== amount || BigInt(amount) > maxUint256) {
        throw new Error('La cantidad de emisión debe ser positiva y expresarse en unidades enteras válidas.');
    }
    return BigInt(amount);
}

export function parseMxDollarAmount(value) {
    if (typeof value !== 'string' || value.length > 79 || value.trim() !== value
        || !/^(?:0|[1-9][0-9]*)(?:\.[0-9]{1,6})?$/.test(value)) {
        throw new Error('Escribe una cantidad positiva de MX$ con punto y hasta 6 decimales, sin separadores de miles.');
    }
    const [whole, fraction = ''] = value.split('.');
    const amount = BigInt(whole) * unit + BigInt(fraction.padEnd(6, '0'));
    if (amount <= 0n || amount > maxUint256) {
        throw new Error('La cantidad de MX$ debe ser mayor que cero y no superar el límite del contrato.');
    }
    return amount;
}

export function formatMxDollarAmount(value) {
    const isDecimalString = typeof value === 'string' && value.length <= 78
        && value.trim() === value && /^[0-9]+$/.test(value);
    if (typeof value !== 'bigint' && !isQuantity(value) && !isDecimalString) {
        throw new Error('El saldo de MX$ debe expresarse en unidades enteras.');
    }
    const amount = BigInt(value);
    if (amount < 0n || amount > maxUint256) {
        throw new Error('El saldo de MX$ está fuera del rango del contrato.');
    }
    const fraction = (amount % unit).toString().padStart(6, '0').replace(/0+$/, '');
    return `${amount / unit}${fraction ? `.${fraction}` : ''}`;
}

export function contractReadData(kind) {
    if (typeof kind !== 'string' || !Object.hasOwn(readData, kind)) {
        throw new Error('La consulta no corresponde a una función de MX$ permitida.');
    }
    return readData[kind];
}

export function makeIssuanceTransaction({ kind, amount, recipient, account, chainId, contractAddress }, expectedChainId = CHAIN_ID) {
    const network = issuanceNetwork(expectedChainId);
    assertChain(chainId, network.chainId);
    if (!sameAddress(account, ADMIN_ADDRESS)) {
        throw new Error(`Selecciona la cuenta administradora ${ADMIN_ADDRESS} en MetaMask.`);
    }
    const target = validateContractAddress(contractAddress, expectedChainId);
    let data;
    if (['grant', 'grant-pauser'].includes(kind) && amount === undefined && recipient === undefined) {
        const role = kind === 'grant' ? MINTER_ROLE : PAUSER_ROLE;
        data = `0x2f2ff15d${role.slice(2)}${addressWord}`;
    } else if (kind === 'mint' && recipient === undefined) {
        data = `0x40c10f19${addressWord}${baseUnits(amount).toString(16).padStart(64, '0')}`;
    } else if (kind === 'transfer') {
        if (typeof recipient !== 'string' || recipient.length !== 42 || !/^0x[0-9a-f]{40}$/i.test(recipient)
            || /^0x0{40}$/i.test(recipient) || sameAddress(recipient, ADMIN_ADDRESS) || sameAddress(recipient, target)) {
            throw new Error('El destinatario debe ser una dirección válida distinta del emisor y del contrato MX$.');
        }
        data = `0xa9059cbb${recipient.slice(2).toLowerCase().padStart(64, '0')}${baseUnits(amount).toString(16).padStart(64, '0')}`;
    } else if (kind === 'burn' && recipient === undefined) {
        data = `0x42966c68${baseUnits(amount).toString(16).padStart(64, '0')}`;
    } else if (['pause', 'unpause'].includes(kind) && amount === undefined && recipient === undefined) {
        data = kind === 'pause' ? '0x8456cb59' : '0x3f4ba83a';
    } else {
        throw new Error('La operación de emisión no es válida.');
    }
    return { from: ADMIN_ADDRESS, to: target, chainId: network.chainId, value: '0x0', data };
}

export function issuanceEvent(record, contractAddress, expectedChainId = CHAIN_ID) {
    const network = issuanceNetwork(expectedChainId);
    makeIssuanceTransaction({ ...record, account: ADMIN_ADDRESS, chainId: network.chainId, contractAddress }, network.chainId);
    if (['grant', 'grant-pauser'].includes(record.kind)) {
        return {
            topics: [roleGrantedTopic, record.kind === 'grant' ? MINTER_ROLE : PAUSER_ROLE, `0x${addressWord}`, `0x${addressWord}`],
            data: '0x',
        };
    }
    if (['pause', 'unpause'].includes(record.kind)) {
        return { topics: [record.kind === 'pause' ? pausedTopic : unpausedTopic], data: `0x${addressWord}` };
    }
    const from = record.kind === 'mint' ? '0'.repeat(64) : addressWord;
    const to = record.kind === 'burn' ? '0'.repeat(64)
        : record.kind === 'transfer' ? record.recipient.slice(2).toLowerCase().padStart(64, '0') : addressWord;
    return {
        topics: [transferTopic, `0x${from}`, `0x${to}`],
        data: `0x${baseUnits(record.amount).toString(16).padStart(64, '0')}`,
    };
}

export function validateIssuanceReceipt({ record, receipt, transaction, contractAddress, expectedChainId = CHAIN_ID }) {
    const network = issuanceNetwork(expectedChainId);
    const target = validateContractAddress(contractAddress, expectedChainId);
    if (!record || !sameHash(record.hash, record.hash)
        || !receipt || !['0x0', '0x1'].includes(receipt.status)
        || !transaction || !sameHash(transaction.hash, record.hash) || !sameHash(receipt.transactionHash, record.hash)) {
        throw new Error('La confirmación no corresponde a la transacción de emisión registrada.');
    }
    const expected = makeIssuanceTransaction({
        kind: record.kind, amount: record.amount, recipient: record.recipient, account: ADMIN_ADDRESS, chainId: network.chainId, contractAddress: target,
    }, network.chainId);
    assertChain(transaction.chainId, network.chainId);
    if (!network.testnet) {
        assertMainnetReceiptBlock(receipt, transaction);
    }
    if (!isQuantity(record.nonce) || !isQuantity(transaction.nonce) || BigInt(record.nonce) !== BigInt(transaction.nonce)) {
        throw new Error('La transacción no corresponde al número de operación registrado.');
    }
    if (!sameAddress(transaction.from, ADMIN_ADDRESS) || !sameAddress(receipt.from, ADMIN_ADDRESS)
        || !sameAddress(transaction.to, target) || !sameAddress(receipt.to, target)) {
        throw new Error('La operación no corresponde al contrato MX$ y la cuenta administradora previstos.');
    }
    if (!isQuantity(transaction.value) || BigInt(transaction.value) !== 0n
        || typeof transaction.input !== 'string' || transaction.input.toLowerCase() !== expected.data.toLowerCase()) {
        throw new Error('La operación cambia el permiso, destinatario o cantidad, o envía ETH al contrato.');
    }
    if (receipt.status === '0x0') return 'failed';

    if (!Array.isArray(receipt.logs)) {
        throw new Error('La confirmación no contiene los eventos de MX$ esperados.');
    }
    const logs = receipt.logs.filter(log => sameAddress(log?.address, target));
    const { topics, data } = issuanceEvent(record, target, network.chainId);
    const log = logs[0];
    if (logs.length !== 1 || log.removed === true
        || (!network.testnet && (log.removed !== false || !sameHash(log.transactionHash, record.hash)
            || !sameHash(log.blockHash, receipt.blockHash) || !isQuantity(log.blockNumber)
            || BigInt(log.blockNumber) !== BigInt(receipt.blockNumber)))
        || (log.transactionHash !== undefined && !sameHash(log.transactionHash, record.hash))
        || !Array.isArray(log.topics) || log.topics.length !== topics.length
        || !topics.every((topic, index) => sameHash(log.topics[index], topic))
        || typeof log.data !== 'string' || log.data.toLowerCase() !== data) {
        throw new Error('La confirmación no contiene el evento exacto del permiso o la emisión de MX$.');
    }
    return 'confirmed';
}

export function assertMainnetReceiptBlock(receipt, transaction) {
    if (!isQuantity(receipt?.blockNumber) || BigInt(receipt.blockNumber) === 0n
        || !isQuantity(transaction?.blockNumber) || BigInt(transaction.blockNumber) !== BigInt(receipt.blockNumber)
        || !sameHash(receipt.blockHash, receipt.blockHash) || /^0x0{64}$/i.test(receipt.blockHash)
        || !sameHash(transaction.blockHash, receipt.blockHash)) {
        throw new Error('La confirmación no está vinculada al mismo bloque de Base Mainnet.');
    }
}

export function validateCancellationReceipt({ record, receipt, transaction, expectedChainId = CHAIN_ID }) {
    if (!record || !sameHash(record.hash, record.hash)
        || !receipt || receipt.status !== '0x1' || !transaction
        || !sameHash(receipt.transactionHash, record.hash) || !sameHash(transaction.hash, record.hash)) {
        throw new Error('La confirmación no corresponde a una cancelación exitosa registrada.');
    }
    assertChain(transaction.chainId, expectedChainId);
    if (!issuanceNetwork(expectedChainId).testnet) assertMainnetReceiptBlock(receipt, transaction);
    if (!isQuantity(record.nonce) || !isQuantity(transaction.nonce) || BigInt(record.nonce) !== BigInt(transaction.nonce)) {
        throw new Error('La cancelación no corresponde al número de operación registrado.');
    }
    if (!sameAddress(transaction.from, ADMIN_ADDRESS) || !sameAddress(receipt.from, ADMIN_ADDRESS)
        || !sameAddress(transaction.to, ADMIN_ADDRESS) || !sameAddress(receipt.to, ADMIN_ADDRESS)) {
        throw new Error('La cancelación debe ser una operación de la cuenta administradora hacia sí misma.');
    }
    if (!isQuantity(transaction.value) || BigInt(transaction.value) !== 0n || transaction.input !== '0x'
        || !Array.isArray(receipt.logs) || receipt.logs.length !== 0) {
        throw new Error('La cancelación debe tener valor cero, sin instrucciones ni eventos.');
    }
    if (!isQuantity(receipt.blockNumber) || BigInt(receipt.blockNumber) === 0n
        || !isQuantity(transaction.blockNumber) || BigInt(transaction.blockNumber) !== BigInt(receipt.blockNumber)) {
        throw new Error('La cancelación no tiene un bloque de confirmación válido.');
    }
    return 'cancelled';
}
