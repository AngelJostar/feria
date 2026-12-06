import { ADMIN_ADDRESS, CHAIN_ID } from './deployment.mjs';
import { makeIssuanceTransaction, parseMxDollarAmount, issuanceNetwork } from './issuance-contract.mjs';

export { MINTER_ROLE, PAUSER_ROLE, contractReadData, formatMxDollarAmount, parseMxDollarAmount, validateContractAddress,
    makeIssuanceTransaction as makeTreasuryTransaction, issuanceEvent as treasuryEvent,
    validateIssuanceReceipt as validateTreasuryReceipt } from './issuance-contract.mjs';
export { validateSponsoredIssuanceReceipt as validateSponsoredTreasuryReceipt } from './sponsored-receipt.mjs';

export const TREASURY_OPERATIONS = Object.freeze(['grant', 'mint', 'transfer', 'burn', 'grant-pauser', 'pause', 'unpause']);

export function prepareTreasuryOperation(kind, rawAmount = '', recipient, contractAddress, chainId = CHAIN_ID) {
    const network = issuanceNetwork(chainId);
    if (!TREASURY_OPERATIONS.includes(kind) || typeof rawAmount !== 'string') {
        throw new Error('La operación de tesorería no es válida.');
    }
    const operation = { kind };
    if (['mint', 'transfer', 'burn'].includes(kind)) {
        operation.amount = parseMxDollarAmount(rawAmount.trim()).toString();
    } else if (rawAmount.trim() !== '') {
        throw new Error('Esta operación no recibe una cantidad.');
    }
    if (kind === 'transfer') {
        operation.recipient = typeof recipient === 'string' ? recipient.trim() : recipient;
    } else if (recipient !== undefined) {
        throw new Error('Esta operación sólo corresponde a la cuenta de tesorería.');
    }
    makeIssuanceTransaction({ ...operation, account: ADMIN_ADDRESS, chainId: network.chainId, contractAddress }, network.chainId);
    return operation;
}
