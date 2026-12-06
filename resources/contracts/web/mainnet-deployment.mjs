export const CHAIN_ID = '0x2105';
export const ADMIN_ADDRESS = '0x51b2F492dd67862b6A206e71c0B787FeeA4cb933';
export const DEPLOYMENT_STORAGE_KEY = `feria.mx-dollar.mainnet.deployment.${CHAIN_ID}.${ADMIN_ADDRESS.toLowerCase()}`;

const addressPattern = /^0x[0-9a-f]{40}(?![\s\S])/i;
const hashPattern = /^0x[0-9a-f]{64}(?![\s\S])/i;
const bytecodePattern = /^0x(?:[0-9a-f]{2})+(?![\s\S])/i;
const quantityPattern = /^0x[0-9a-f]+(?![\s\S])/i;

function sameAddress(address, expected) {
    return typeof address === 'string' && addressPattern.test(address)
        && address.toLowerCase() === expected.toLowerCase();
}

function assertChain(chainId) {
    if (typeof chainId !== 'string' || !quantityPattern.test(chainId) || BigInt(chainId) !== BigInt(CHAIN_ID)) {
        throw new Error('Selecciona Base Mainnet (8453) en MetaMask.');
    }
}

export function validateArtifact(artifact) {
    if (!artifact || artifact.contractName !== 'MXDollar' || artifact.sourceName !== 'src/MXDollar.sol') {
        throw new Error('El archivo no corresponde al candidato MX$ para Base Mainnet.');
    }
    if (typeof artifact.bytecode !== 'string' || !bytecodePattern.test(artifact.bytecode)
        || (artifact.bytecode.length - 2) / 2 + 32 > 49_152) {
        throw new Error('El código de creación del contrato no es válido.');
    }
    if (typeof artifact.deployedBytecode !== 'string' || !bytecodePattern.test(artifact.deployedBytecode)
        || (artifact.deployedBytecode.length - 2) / 2 > 24_576) {
        throw new Error('El código publicado esperado del contrato no es válido.');
    }
    const constructors = Array.isArray(artifact.abi) ? artifact.abi.filter(item => item?.type === 'constructor') : [];
    const constructor = constructors[0];
    if (Array.isArray(artifact.abi) && artifact.abi.some(item => item?.name === 'cap')) {
        throw new Error('El candidato MX$ aprobado no tiene un tope económico configurado.');
    }
    if (constructors.length !== 1 || constructor.stateMutability !== 'nonpayable'
        || !Array.isArray(constructor.inputs) || constructor.inputs.length !== 1
        || constructor.inputs[0]?.type !== 'address' || constructor.inputs[0]?.name !== 'initialAdmin') {
        throw new Error('El constructor de MX$ debe recibir únicamente la dirección administradora.');
    }
    for (const references of [artifact.linkReferences, artifact.deployedLinkReferences ?? {}, artifact.immutableReferences ?? {}]) {
        if (!references || typeof references !== 'object' || Array.isArray(references) || Object.keys(references).length !== 0) {
            throw new Error('El contrato contiene bibliotecas sin enlazar.');
        }
    }
    return artifact;
}

export function makeDeploymentTransaction(artifact, account, chainId) {
    assertChain(chainId);
    if (!sameAddress(account, ADMIN_ADDRESS)) {
        throw new Error(`Selecciona la cuenta administradora ${ADMIN_ADDRESS} en MetaMask.`);
    }
    validateArtifact(artifact);
    return {
        from: ADMIN_ADDRESS,
        chainId: CHAIN_ID,
        data: artifact.bytecode + ADMIN_ADDRESS.slice(2).toLowerCase().padStart(64, '0'),
        value: '0x0',
    };
}

export function formatEth(wei) {
    if (typeof wei !== 'bigint' && (typeof wei !== 'string' || !/^(?:[0-9]+|0x[0-9a-f]+)$/i.test(wei))) {
        throw new Error('El saldo debe expresarse en unidades enteras de wei.');
    }
    const amount = BigInt(wei);
    if (amount < 0n) {
        throw new Error('El saldo no puede ser negativo.');
    }
    const unit = 10n ** 18n;
    const remainder = (amount % unit).toString().padStart(18, '0').replace(/0+$/, '');
    return `${amount / unit}${remainder ? `.${remainder}` : ''}`;
}

export function validateDeploymentReceipt(receipt, transaction, artifact) {
    const expected = makeDeploymentTransaction(artifact, ADMIN_ADDRESS, CHAIN_ID);
    if (!receipt || receipt.status !== '0x1') {
        throw new Error('El despliegue aún no tiene una confirmación exitosa.');
    }
    if (!transaction || typeof transaction.hash !== 'string' || !hashPattern.test(transaction.hash)
        || typeof receipt.transactionHash !== 'string'
        || receipt.transactionHash.toLowerCase() !== transaction.hash.toLowerCase()) {
        throw new Error('La confirmación no corresponde a la transacción consultada.');
    }
    if (!sameAddress(transaction.from, ADMIN_ADDRESS) || !sameAddress(receipt.from, ADMIN_ADDRESS)
        || transaction.to !== null || receipt.to !== null) {
        throw new Error('La operación no es una creación de contrato desde la cuenta administradora.');
    }
    if (transaction.chainId !== undefined) {
        assertChain(transaction.chainId);
    }
    if (typeof transaction.value !== 'string' || !quantityPattern.test(transaction.value) || BigInt(transaction.value) !== 0n
        || typeof transaction.input !== 'string' || transaction.input.toLowerCase() !== expected.data.toLowerCase()) {
        throw new Error('La transacción no contiene el contrato y administrador previstos, o envía ETH al contrato.');
    }
    if (typeof receipt.contractAddress !== 'string' || !addressPattern.test(receipt.contractAddress)
        || /^0x0{40}$/i.test(receipt.contractAddress)) {
        throw new Error('La confirmación no contiene una dirección de contrato válida.');
    }
    return receipt.contractAddress;
}

export const PILOT_LOCK_KEY = 'feria.mx-dollar.mainnet.8453.pilot';
export const PILOT_STORAGE_KEY = `${PILOT_LOCK_KEY}.${ADMIN_ADDRESS.toLowerCase()}`;
export const INITIAL_MINT_UNITS = '1000000000';
export const INITIAL_MINT = '1000';
export const validateMainnetArtifact = validateArtifact;

export function validateMainnetConfig(config) {
    if (!config || config.chainId !== 8453 || config.network !== 'base-mainnet'
        || config.rpcUrl !== 'https://mainnet.base.org' || config.decimals !== 6
        || !sameAddress(config.adminAddress, ADMIN_ADDRESS) || !sameAddress(config.treasuryAddress, ADMIN_ADDRESS)
        || config.initialMint !== INITIAL_MINT || config.initialMintUnits !== INITIAL_MINT_UNITS) {
        throw new Error('La configuración del piloto MX$ no corresponde a Base Mainnet y 1,000 MX$.');
    }
    const contractAddress = config.contractAddress ?? null;
    const deploymentBlock = config.deploymentBlock ?? null;
    if ((contractAddress === null && deploymentBlock !== null)
        || (contractAddress !== null && (!sameAddress(contractAddress, contractAddress)
            || /^0x0{40}$/i.test(contractAddress) || sameAddress(contractAddress, ADMIN_ADDRESS)
            || !Number.isSafeInteger(deploymentBlock) || deploymentBlock <= 0))) {
        throw new Error('El contrato Mainnet configurado debe incluir su bloque de despliegue.');
    }
    return Object.freeze({ chainId: 8453, network: 'base-mainnet', rpcUrl: 'https://mainnet.base.org',
        adminAddress: ADMIN_ADDRESS, treasuryAddress: ADMIN_ADDRESS, decimals: 6,
        initialMint: INITIAL_MINT, initialMintUnits: INITIAL_MINT_UNITS,
        contractAddress: contractAddress?.toLowerCase() ?? null, deploymentBlock });
}
