import { ADMIN_ADDRESS, CHAIN_ID } from './deployment.mjs';
import { validateContractAddress, issuanceEvent, makeIssuanceTransaction, issuanceNetwork } from './issuance-contract.mjs';

const delegationManager = '0xdb9b1e94b5b69df7e401ddbede43491141047db3';
const redeemSelector = 'cef6d209';
const redeemedTopic = '0x40dadaa36c6c2e3d7317e24757451ffb2d603d875f0ad5e92c5dd156573b1873';
const addressWord = address => address.slice(2).toLowerCase().padStart(64, '0');
const word = value => BigInt(value).toString(16).padStart(64, '0');

function validHex(value, bytes) {
    return typeof value === 'string' && value.length === 2 + bytes * 2 && value.trim() === value && /^0x[0-9a-f]+$/i.test(value);
}

function sameHex(value, expected, bytes) {
    return validHex(value, bytes) && validHex(expected, bytes) && value.toLowerCase() === expected.toLowerCase();
}

function quantity(value) {
    return typeof value === 'string' && value.length <= 66 && value.trim() === value && /^0x[0-9a-f]+$/i.test(value);
}

function reject() {
    throw new Error('La confirmación patrocinada no coincide con la operación MX$ enviada por MetaMask.');
}

function readWord(hex, offset) {
    if (!Number.isSafeInteger(offset) || offset < 0 || offset % 32 !== 0 || (offset + 32) * 2 > hex.length) reject();
    return hex.slice(offset * 2, (offset + 32) * 2);
}

function readOffset(hex, offset) {
    const value = BigInt(`0x${readWord(hex, offset)}`);
    if (value > BigInt(hex.length / 2)) reject();
    return Number(value);
}

function oneBytesArray(hex, offset) {
    if (readWord(hex, offset) !== word(1) || readWord(hex, offset + 32) !== word(32)) reject();
    const length = readOffset(hex, offset + 64);
    const dataStart = offset + 96;
    const dataEnd = dataStart + length;
    const end = dataStart + Math.ceil(length / 32) * 32;
    if (end * 2 > hex.length || !/^0*$/.test(hex.slice(dataEnd * 2, end * 2))) reject();
    return { data: hex.slice(dataStart * 2, dataEnd * 2), end };
}

function decodeSingleExecution(input, sender) {
    if (typeof input !== 'string' || input.length > 262_146 || !/^0x(?:[0-9a-f]{2})+$/i.test(input)
        || input.trim() !== input || input.slice(2, 10).toLowerCase() !== redeemSelector) reject();
    const hex = input.slice(10).toLowerCase();
    if (hex.length % 64 !== 0 || readWord(hex, 0) !== word(96)) reject();
    const permission = oneBytesArray(hex, 96);
    const modeOffset = readOffset(hex, 32);
    if (modeOffset !== permission.end || readWord(hex, modeOffset) !== word(1)
        || readWord(hex, modeOffset + 32) !== word(0)) reject();
    const executionOffset = readOffset(hex, 64);
    if (executionOffset !== modeOffset + 64) reject();
    const execution = oneBytesArray(hex, executionOffset);
    if (execution.end * 2 !== hex.length) reject();

    const context = permission.data;
    if (context.length % 64 !== 0 || readWord(context, 0) !== word(32)
        || readWord(context, 32) !== word(1) || readWord(context, 64) !== word(32)) reject();
    const tupleStart = 96;
    const delegate = readWord(context, tupleStart);
    if (![word(0xa11), addressWord(sender)].includes(delegate)
        || readWord(context, tupleStart + 32) !== addressWord(ADMIN_ADDRESS)
        || readWord(context, tupleStart + 64) !== 'f'.repeat(64)) reject();
    const caveatsOffset = readOffset(context, tupleStart + 96);
    const signatureOffset = readOffset(context, tupleStart + 160);
    if (caveatsOffset !== 192 || signatureOffset < caveatsOffset + 32 || signatureOffset % 32 !== 0) reject();
    const signatureLength = readOffset(context, tupleStart + signatureOffset);
    const signatureStart = tupleStart + signatureOffset + 32;
    const signatureEnd = signatureStart + signatureLength;
    if (signatureLength === 0 || signatureLength > 4096
        || (signatureStart + Math.ceil(signatureLength / 32) * 32) * 2 !== context.length
        || !/^0*$/.test(context.slice(signatureEnd * 2))) reject();

    return {
        execution: execution.data,
        redeemedData: `0x${word(32)}${context.slice(tupleStart * 2)}`,
    };
}

function boundLog(log, receipt) {
    return log?.removed === false && sameHex(log.transactionHash, receipt.transactionHash, 32)
        && sameHex(log.blockHash, receipt.blockHash, 32) && quantity(log.blockNumber)
        && BigInt(log.blockNumber) === BigInt(receipt.blockNumber);
}

export function validateSponsoredIssuanceReceipt({ record, receipt, transaction, walletHash, contractAddress, expectedChainId = CHAIN_ID }) {
    const network = issuanceNetwork(expectedChainId);
    const target = validateContractAddress(contractAddress, network.chainId);
    if (!record || record.state !== 'pending' || !sameHex(record.hash, walletHash, 32)
        || !receipt || receipt.status !== '0x1' || !transaction
        || !sameHex(transaction.hash, walletHash, 32) || !sameHex(receipt.transactionHash, walletHash, 32)
        || !quantity(transaction.chainId) || BigInt(transaction.chainId) !== BigInt(network.chainId)
        || !quantity(receipt.blockNumber) || BigInt(receipt.blockNumber) === 0n
        || !quantity(transaction.blockNumber) || BigInt(transaction.blockNumber) !== BigInt(receipt.blockNumber)
        || !sameHex(transaction.blockHash, receipt.blockHash, 32)
        || !sameHex(transaction.to, delegationManager, 20) || !sameHex(receipt.to, delegationManager, 20)
        || !sameHex(transaction.from, receipt.from, 20) || /^0x0{40}$/i.test(transaction.from)
        || !quantity(transaction.value) || BigInt(transaction.value) !== 0n || !Array.isArray(receipt.logs)) reject();

    const expected = makeIssuanceTransaction({ ...record, account: ADMIN_ADDRESS, chainId: network.chainId, contractAddress: target }, network.chainId);
    const decoded = decodeSingleExecution(transaction.input, transaction.from);
    const packedExecution = target.slice(2).toLowerCase() + word(0) + expected.data.slice(2).toLowerCase();
    if (decoded.execution !== packedExecution) reject();

    const tokenLogs = receipt.logs.filter(log => sameHex(log?.address, target, 20));
    const tokenLog = tokenLogs[0];
    const { topics, data } = issuanceEvent(record, target, network.chainId);
    if (tokenLogs.length !== 1 || !boundLog(tokenLog, receipt) || !Array.isArray(tokenLog.topics)
        || tokenLog.topics.length !== topics.length || !topics.every((topic, index) => sameHex(tokenLog.topics[index], topic, 32))
        || typeof tokenLog.data !== 'string' || tokenLog.data.toLowerCase() !== data) reject();

    const delegationLogs = receipt.logs.filter(log => sameHex(log?.address, delegationManager, 20));
    const delegationLog = delegationLogs[0];
    if (delegationLogs.length !== 1 || !boundLog(delegationLog, receipt) || !Array.isArray(delegationLog.topics)
        || delegationLog.topics.length !== 3 || !sameHex(delegationLog.topics[0], redeemedTopic, 32)
        || !sameHex(delegationLog.topics[1], `0x${addressWord(ADMIN_ADDRESS)}`, 32)
        || !sameHex(delegationLog.topics[2], `0x${addressWord(transaction.from)}`, 32)
        || typeof delegationLog.data !== 'string' || delegationLog.data.toLowerCase() !== decoded.redeemedData) reject();
    return 'confirmed';
}
