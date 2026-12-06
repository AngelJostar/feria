import { ADMIN_ADDRESS, CHAIN_ID, DEPLOYMENT_STORAGE_KEY, formatEth, makeDeploymentTransaction, validateArtifact, validateDeploymentReceipt } from './deployment.mjs';
import { validateDeploymentConfig } from './deployment-config.mjs';

const ui = Object.fromEntries([...document.querySelectorAll('[id]')].map(element => [element.id, element]));
const rpcUrl = 'https://sepolia.base.org';
const storageKey = DEPLOYMENT_STORAGE_KEY;
const providerChoices = new Map();
let artifact;
let deploymentConfig;
let configurationLoaded = false;
let provider;
let connected = false;
let busy = false;
let revision = 0;
let pollTimer;
let checking = false;

window.addEventListener('eip6963:announceProvider', event => {
    if (event.detail?.info?.rdns === 'io.metamask' && typeof event.detail?.provider?.request === 'function') {
        providerChoices.set(event.detail.info.uuid, event.detail.provider);
    }
});
window.dispatchEvent(new Event('eip6963:requestProvider'));

function journal() {
    const value = localStorage.getItem(storageKey);
    if (!value) return null;
    const record = JSON.parse(value);
    if (!record || !['signing', 'pending', 'confirmed'].includes(record.state)
        || (record.state !== 'signing' && !/^0x[0-9a-f]{64}$/i.test(record.hash))
        || (record.state === 'confirmed' && !/^0x[0-9a-f]{40}$/i.test(record.contractAddress))) {
        throw new Error('No se pudo leer el estado anterior. Revisa la actividad de MetaMask antes de continuar.');
    }
    return record;
}

function saveJournal(record) {
    localStorage.setItem(storageKey, JSON.stringify(record));
}

function updateControls() {
    const record = journal();
    const unavailable = !configurationLoaded || Boolean(deploymentConfig?.contractAddress);
    ui.connect.disabled = busy || !artifact || unavailable;
    ui.connect.textContent = connected ? 'Actualizar conexión' : 'Conectar MetaMask';
    ui.review.disabled = busy || !connected || Boolean(record) || unavailable;
    ui.deploy.disabled = busy || !connected || Boolean(record) || unavailable;
    ui.check.hidden = !record?.hash;
    ui.check.disabled = busy || checking;
    ui.recovery.hidden = record?.state !== 'signing';
    ui.recover.disabled = busy || checking;
}

function assertDeploymentAvailable() {
    if (!configurationLoaded) throw new Error('No se pudo comprobar la configuración. Recarga la página antes de crear un contrato.');
    if (deploymentConfig.contractAddress) throw new Error('MX$ ya tiene un contrato configurado. Continúa a emisión.');
}

function showConfiguredContract() {
    ui.pageTitle.textContent = 'MX$';
    ui.pageIntro.textContent = 'Administra el contrato de prueba de Feria.';
    ui.result.hidden = false;
    ui.resultTitle.textContent = 'Contrato configurado';
    ui.contractAddress.textContent = deploymentConfig.contractAddress;
    ui.deploymentBlock.textContent = `Bloque de despliegue: ${deploymentConfig.deploymentBlock}`;
    ui.explorer.href = `https://sepolia.basescan.org/address/${deploymentConfig.contractAddress}`;
    ui.issuanceLink.hidden = false;
    ui.status.textContent = 'Contrato configurado. Continúa a emisión para consultar su estado.';
}

function showMessage(message) {
    ui.reviewDialog.close();
    ui.messageText.textContent = message;
    if (!ui.messageDialog.open) ui.messageDialog.showModal();
}

function explainError(error) {
    if (error?.code === 4001) return 'La solicitud fue cancelada en MetaMask.';
    if (error?.code === -32002) return 'Ya hay una solicitud pendiente. Abre MetaMask para revisarla.';
    return error?.message || 'No se pudo completar la solicitud. Intenta nuevamente.';
}

async function rpc(method, params = []) {
    const response = await fetch(rpcUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }),
        signal: AbortSignal.timeout(20000),
    });
    if (!response.ok) throw new Error('No se pudo consultar Base Sepolia. Intenta nuevamente.');
    const body = await response.json();
    if (body.error || !Object.hasOwn(body, 'result')) throw new Error(body.error?.message || 'Base Sepolia devolvió una respuesta incompleta.');
    return body.result;
}

async function readBalance() {
    const chain = await rpc('eth_chainId');
    if (BigInt(chain) !== BigInt(CHAIN_ID)) throw new Error('La conexión de consulta no corresponde a Base Sepolia.');
    const balance = await rpc('eth_getBalance', [ADMIN_ADDRESS, 'latest']);
    ui.balance.textContent = `${formatEth(balance)} ETH de prueba disponibles`;
    return BigInt(balance);
}

function invalidateConnection() {
    revision++;
    connected = false;
    ui.reviewDialog.close();
    ui.status.textContent = 'La cuenta o la red cambió. Vuelve a conectar MetaMask.';
    updateControls();
}

async function chooseProvider() {
    window.dispatchEvent(new Event('eip6963:requestProvider'));
    await new Promise(resolve => setTimeout(resolve, 150));
    if (providerChoices.size > 1) throw new Error('Hay más de una extensión MetaMask disponible. Deja activa solo la que contiene tu cuenta de prueba.');
    let selected = [...providerChoices.values()][0];
    if (!selected && window.ethereum?.isMetaMask && !window.ethereum?.isCoinbaseWallet) selected = window.ethereum;
    if (!selected) throw new Error('Abre esta página en el navegador donde instalaste MetaMask.');
    if (provider !== selected) {
        provider?.removeListener?.('accountsChanged', invalidateConnection);
        provider?.removeListener?.('chainChanged', invalidateConnection);
        provider?.removeListener?.('disconnect', invalidateConnection);
        provider = selected;
        provider.on?.('accountsChanged', invalidateConnection);
        provider.on?.('chainChanged', invalidateConnection);
        provider.on?.('disconnect', invalidateConnection);
    }
}

async function currentTransaction() {
    if (!provider) throw new Error('Conecta MetaMask antes de continuar.');
    const version = revision;
    const [accounts, chainId] = await Promise.all([
        provider.request({ method: 'eth_accounts' }),
        provider.request({ method: 'eth_chainId' }),
    ]);
    const transaction = makeDeploymentTransaction(artifact, accounts?.[0], chainId);
    if (version !== revision) throw new Error('La cuenta o la red cambió durante la revisión. Vuelve a conectar.');
    return transaction;
}

ui.connect.addEventListener('click', async () => {
    busy = true;
    updateControls();
    try {
        assertDeploymentAvailable();
        await chooseProvider();
        await provider.request({ method: 'eth_requestAccounts' });
        const chain = await provider.request({ method: 'eth_chainId' });
        if (BigInt(chain) !== BigInt(CHAIN_ID)) {
            await provider.request({ method: 'wallet_switchEthereumChain', params: [{ chainId: CHAIN_ID }] });
        }
        await currentTransaction();
        await readBalance();
        connected = true;
        ui.status.textContent = journal() ? 'MetaMask conectado. Hay una solicitud registrada.' : 'MetaMask conectado a Base Sepolia. Todo listo para revisar.';
    } catch (error) {
        connected = false;
        showMessage(explainError(error));
    } finally {
        busy = false;
        updateControls();
    }
});

ui.review.addEventListener('click', async () => {
    busy = true;
    updateControls();
    try {
        assertDeploymentAvailable();
        if (journal()) throw new Error('Ya existe una solicitud de despliegue. Comprueba su confirmación.');
        const version = revision;
        const { chainId, ...transaction } = await currentTransaction();
        await provider.request({ method: 'eth_estimateGas', params: [transaction] });
        if (await readBalance() === 0n) throw new Error('Esta billetera necesita ETH de prueba para las comisiones.');
        if (version !== revision) throw new Error('La cuenta o la red cambió. Vuelve a conectar.');
        ui.reviewDialog.showModal();
    } catch (error) {
        showMessage(explainError(error));
    } finally {
        busy = false;
        updateControls();
    }
});

ui.deploy.addEventListener('click', async () => {
    ui.reviewDialog.close();
    busy = true;
    updateControls();
    try {
        assertDeploymentAvailable();
        if (!navigator.locks) throw new Error('Abre esta página en una versión actual de Edge o Chrome.');
        await navigator.locks.request(storageKey, { ifAvailable: true }, async lock => {
            if (!lock) throw new Error('Ya hay una solicitud abierta en otra pestaña.');
            if (journal()) throw new Error('Ya existe una solicitud. Comprueba su estado antes de continuar.');
            const transaction = await currentTransaction();
            saveJournal({ state: 'signing', createdAt: new Date().toISOString() });
            ui.status.textContent = 'Revisa el contrato y la comisión en MetaMask.';
            try {
                const hash = await provider.request({ method: 'eth_sendTransaction', params: [transaction] });
                if (!/^0x[0-9a-f]{64}$/i.test(hash)) throw new Error('MetaMask no devolvió un hash válido. Revisa su actividad.');
                saveJournal({ state: 'pending', hash });
            } catch (error) {
                if (error?.code === 4001) {
                    localStorage.removeItem(storageKey);
                    ui.status.textContent = 'Solicitud cancelada. Puedes volver a revisar el despliegue.';
                } else ui.status.textContent = 'Resultado pendiente. Revisa la actividad de MetaMask antes de intentar de nuevo.';
                throw error;
            }
        });
        await checkConfirmation();
    } catch (error) {
        showMessage(explainError(error));
    } finally {
        busy = false;
        updateControls();
    }
});

async function checkConfirmation() {
    if (checking) return;
    const record = journal();
    if (!record?.hash) return;
    clearTimeout(pollTimer);
    checking = true;
    try {
        const chain = await rpc('eth_chainId');
        if (BigInt(chain) !== BigInt(CHAIN_ID)) throw new Error('La conexión no corresponde a Base Sepolia.');
        const receipt = await rpc('eth_getTransactionReceipt', [record.hash]);
        ui.result.hidden = false;
        ui.explorer.href = `https://sepolia.basescan.org/tx/${record.hash}`;
        if (!receipt) {
            ui.resultTitle.textContent = 'Esperando confirmación';
            ui.status.textContent = 'La transacción está enviada. Esperando a Base Sepolia…';
            pollTimer = setTimeout(() => void checkConfirmation(), 5000);
            return;
        }
        const transaction = await rpc('eth_getTransactionByHash', [record.hash]);
        if (receipt.transactionHash?.toLowerCase() !== record.hash.toLowerCase()
            || transaction?.hash?.toLowerCase() !== record.hash.toLowerCase()) {
            throw new Error('La respuesta no corresponde a la transacción enviada.');
        }
        const address = validateDeploymentReceipt(receipt, transaction, artifact);
        if (deploymentConfig?.contractAddress && address.toLowerCase() !== deploymentConfig.contractAddress) {
            throw new Error('La solicitud guardada corresponde a otro contrato. Conserva su hash y revisa el contrato configurado.');
        }
        const code = await rpc('eth_getCode', [address, receipt.blockNumber]);
        if (code.toLowerCase() !== artifact.deployedBytecode.toLowerCase()) throw new Error('El código publicado no coincide con el contrato revisado.');
        if (typeof receipt.blockNumber !== 'string' || !/^0x[0-9a-f]+$/i.test(receipt.blockNumber)
            || BigInt(receipt.blockNumber) <= 0n || BigInt(receipt.blockNumber) > BigInt(Number.MAX_SAFE_INTEGER)) {
            throw new Error('El despliegue no contiene un bloque confirmado válido.');
        }
        saveJournal({ state: 'confirmed', hash: record.hash, contractAddress: address, deploymentBlock: Number(BigInt(receipt.blockNumber)) });
        ui.resultTitle.textContent = 'MX$ creado en Base Sepolia';
        ui.contractAddress.textContent = address;
        ui.deploymentBlock.textContent = `Bloque de despliegue: ${Number(BigInt(receipt.blockNumber))}`;
        ui.issuanceLink.hidden = false;
        ui.status.textContent = 'Contrato verificado. Suministro inicial: 0 MX$.';
        await readBalance();
    } catch (error) {
        ui.status.textContent = 'La confirmación necesita revisión. Conserva el hash y comprueba nuevamente.';
        showMessage(explainError(error));
    } finally {
        checking = false;
        updateControls();
    }
}

ui.check.addEventListener('click', () => void checkConfirmation());
ui.recover.addEventListener('click', async () => {
    busy = true;
    updateControls();
    try {
        if (!navigator.locks) throw new Error('Abre esta página en una versión actual de Edge o Chrome.');
        await navigator.locks.request(storageKey, { ifAvailable: true }, async lock => {
            if (!lock) throw new Error('Hay una solicitud abierta en otra pestaña. Termina esa solicitud primero.');
            if (journal()?.state !== 'signing') throw new Error('El estado de la solicitud cambió. Comprueba su confirmación.');
            const hash = ui.recoveryHash.value.trim();
            if (!/^0x[0-9a-f]{64}$/i.test(hash)) throw new Error('Pega el hash completo de la transacción.');
            const chain = await rpc('eth_chainId');
            if (BigInt(chain) !== BigInt(CHAIN_ID)) throw new Error('La conexión no corresponde a Base Sepolia.');
            const [receipt, transaction] = await Promise.all([
                rpc('eth_getTransactionReceipt', [hash]), rpc('eth_getTransactionByHash', [hash]),
            ]);
            if (receipt?.transactionHash?.toLowerCase() !== hash.toLowerCase()
                || transaction?.hash?.toLowerCase() !== hash.toLowerCase()) {
                throw new Error('La respuesta no corresponde al hash indicado.');
            }
            validateDeploymentReceipt(receipt, transaction, artifact);
            saveJournal({ state: 'pending', hash });
        });
        await checkConfirmation();
    } catch (error) {
        showMessage(explainError(error));
    } finally {
        busy = false;
        updateControls();
    }
});

ui.cancelReview.addEventListener('click', () => ui.reviewDialog.close());
ui.closeMessage.addEventListener('click', () => ui.messageDialog.close());
window.addEventListener('storage', event => {
    if (event.key !== storageKey) return;
    ui.reviewDialog.close();
    updateControls();
    if (journal()?.hash) void checkConfirmation();
});

try {
    const configuration = await fetch('/deployment-config.json', { cache: 'no-store' });
    if (!configuration.ok) throw new Error('No se pudo cargar la configuración del despliegue.');
    deploymentConfig = validateDeploymentConfig(await configuration.json());
    configurationLoaded = true;
    const response = await fetch('/artifact.json', { cache: 'no-store' });
    if (!response.ok) throw new Error('No se pudo cargar el contrato compilado.');
    artifact = validateArtifact(await response.json());
    updateControls();
    if (deploymentConfig.contractAddress) showConfiguredContract();
    await readBalance();
    if (journal()?.hash) await checkConfirmation();
    else if (journal()) ui.status.textContent = 'Hay una solicitud pendiente. Revisa la actividad de MetaMask.';
} catch (error) {
    showMessage(explainError(error));
    updateControls();
}
