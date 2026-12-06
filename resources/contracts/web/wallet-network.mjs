import { validateArtifact as validateTestnetArtifact } from './deployment.mjs';
import { validateDeploymentConfig } from './deployment-config.mjs';
import { validateMainnetArtifact } from './mainnet-deployment.mjs';

export function validateWalletConfig(config) {
    let deployment;
    if (config?.chainId === 84532) {
        deployment = validateDeploymentConfig(config);
    } else if (config?.chainId === 8453) {
        const address = config.contractAddress ?? null;
        const block = config.deploymentBlock ?? null;
        if ((address === null) !== (block === null)
            || (address !== null && (typeof address !== 'string' || !/^0x[0-9a-f]{40}$/i.test(address)
                || address.length !== 42 || /^0x0{40}$/i.test(address)
                || !Number.isSafeInteger(block) || block <= 0))) {
            throw new Error('Configura el contrato MX$ y su bloque de despliegue en Base Mainnet.');
        }
        deployment = { chainId: 8453, contractAddress: address?.toLowerCase() ?? null, deploymentBlock: block };
    } else {
        throw new Error('La red de MX$ debe ser Base Mainnet o Base Sepolia.');
    }
    const mainnet = deployment.chainId === 8453;
    return Object.freeze({ ...deployment,
        chainHex: mainnet ? '0x2105' : '0x14a34',
        networkName: mainnet ? 'Base Mainnet' : 'Base Sepolia',
        networkLabel: mainnet ? 'Base Mainnet' : 'Base Sepolia · Pruebas',
        rpcUrl: mainnet ? 'https://mainnet.base.org' : 'https://sepolia.base.org',
        explorerUrl: mainnet ? 'https://basescan.org' : 'https://sepolia.basescan.org',
        testnet: !mainnet,
    });
}

export function validateWalletArtifact(artifact, config) {
    const network = validateWalletConfig(config);
    return network.testnet ? validateTestnetArtifact(artifact) : validateMainnetArtifact(artifact);
}
