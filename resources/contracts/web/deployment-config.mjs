import { CHAIN_ID, DEPLOYMENT_STORAGE_KEY, validateArtifact, validateDeploymentReceipt } from './deployment.mjs';
import { validateContractAddress } from './issuance-contract.mjs';

export function validateDeploymentConfig(config) {
    if (!config || config.chainId !== 84532) throw new Error('La configuración debe corresponder a Base Sepolia.');
    if (config.contractAddress == null && config.deploymentBlock == null) {
        return { chainId: 84532, contractAddress: null, deploymentBlock: null };
    }
    const contractAddress = validateContractAddress(config.contractAddress);
    if (!Number.isSafeInteger(config.deploymentBlock) || config.deploymentBlock <= 0) {
        throw new Error('Configura el bloque confirmado de despliegue de MX$.');
    }
    return { chainId: 84532, contractAddress, deploymentBlock: config.deploymentBlock };
}

export async function resolveDeploymentConfig({ config, storage, rpc, artifact }) {
    const explicit = validateDeploymentConfig(config);
    validateArtifact(artifact);
    if (explicit.contractAddress) return explicit;

    const raw = storage.getItem(DEPLOYMENT_STORAGE_KEY);
    if (!raw) throw new Error('Primero despliega MX$ desde la página de creación.');
    const record = JSON.parse(raw);
    if (record?.state !== 'confirmed' || !/^0x[0-9a-f]{64}$/i.test(record.hash ?? '')) {
        throw new Error('El despliegue de MX$ todavía no está confirmado.');
    }
    const chain = await rpc('eth_chainId');
    if (typeof chain !== 'string' || !/^0x[0-9a-f]+$/i.test(chain) || BigInt(chain) !== BigInt(CHAIN_ID)) {
        throw new Error('La conexión de consulta no corresponde a Base Sepolia.');
    }
    const [receipt, transaction] = await Promise.all([
        rpc('eth_getTransactionReceipt', [record.hash]), rpc('eth_getTransactionByHash', [record.hash]),
    ]);
    if (receipt?.transactionHash?.toLowerCase() !== record.hash.toLowerCase()) {
        throw new Error('La confirmación no corresponde al despliegue registrado.');
    }
    const address = validateDeploymentReceipt(receipt, transaction, artifact);
    if (address.toLowerCase() !== validateContractAddress(record.contractAddress)) {
        throw new Error('La dirección guardada no corresponde al nuevo contrato MX$.');
    }
    if (typeof receipt.blockNumber !== 'string' || !/^0x[0-9a-f]+$/i.test(receipt.blockNumber)) {
        throw new Error('El despliegue no contiene un bloque confirmado válido.');
    }
    const code = await rpc('eth_getCode', [address, receipt.blockNumber]);
    if (typeof code !== 'string' || code.toLowerCase() !== artifact.deployedBytecode.toLowerCase()) {
        throw new Error('El código del despliegue no corresponde al contrato MX$.');
    }
    return validateDeploymentConfig({ chainId: 84532, contractAddress: address, deploymentBlock: Number(BigInt(receipt.blockNumber)) });
}
