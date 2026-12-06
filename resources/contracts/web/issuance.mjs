import { ADMIN_ADDRESS, CHAIN_ID, formatEth, validateArtifact } from './deployment.mjs';
import { formatMxDollarAmount } from './issuance-contract.mjs';
import { issuanceStorageKey, IssuanceSession } from './issuance-session.mjs';
import { resolveDeploymentConfig } from './deployment-config.mjs';

const ui = Object.fromEntries([...document.querySelectorAll('[id]')].map(element => [element.id, element]));
const providerChoices = new Map();
let provider;
let session;
let state;
let connected = false;
let busy = false;
let pollTimer;
let balanceRefreshRunning = false;
let balanceGeneration = 0;

ui.account.textContent = ADMIN_ADDRESS;
ui.reviewAccount.textContent = ADMIN_ADDRESS;
ui.contractLink.hidden = true;

window.addEventListener('eip6963:announceProvider', event => {
    if (event.detail?.info?.rdns === 'io.metamask' && typeof event.detail?.provider?.request === 'function') {
        providerChoices.set(event.detail.info.uuid, event.detail.provider);
    }
});
window.dispatchEvent(new Event('eip6963:requestProvider'));

function showMessage(message) {
    ui.reviewDialog.close();
    if (session) session.prepared = null;
    ui.messageText.textContent = message;
    if (!ui.messageDialog.open) ui.messageDialog.showModal();
}

function explainError(error) {
    if (error?.code === 4001) return 'La solicitud fue cancelada en MetaMask.';
    if (error?.code === -32002) return 'Hay una solicitud abierta. Revísala en MetaMask.';
    return error?.message || 'No se pudo completar la operación. Intenta nuevamente.';
}

function render() {
    let record;
    let invalidRecord = false;
    try { record = session?.record(); } catch (error) {
        invalidRecord = true;
        showMessage(explainError(error));
    }
    const waiting = ['signing', 'pending'].includes(record?.state);
    const ready = Boolean(session && state && connected && !busy && !waiting && !invalidRecord);
    ui.connect.disabled = busy || !session;
    ui.connect.textContent = connected ? 'Actualizar conexión' : 'Conectar MetaMask';
    ui.grant.disabled = !ready || state?.minter === 1n;
    ui.grant.textContent = state?.minter === 1n ? 'Emisión habilitada' : 'Habilitar emisión';
    ui.reviewMint.disabled = !ready || state?.minter !== 1n || state?.paused !== 0n;
    ui.amount.disabled = ui.reviewMint.disabled;
    ui.send.disabled = busy || !session?.prepared;
    ui.check.disabled = busy;
    ui.recover.disabled = busy;
    ui.check.hidden = record?.state !== 'pending';
    ui.recovery.hidden = !waiting;
    ui.transactionLink.hidden = !record?.hash;
    ui.operation.hidden = !record || record.state === 'cancelled';
    if (record?.hash) ui.explorer.href = `https://sepolia.basescan.org/tx/${record.hash}`;
    if (record) {
        const label = record.kind === 'grant' ? 'Habilitar emisión' : `${record.kind === 'transfer' ? 'Distribuir' : 'Emitir'} ${formatMxDollarAmount(BigInt(record.amount))} MX$`;
        ui.operationTitle.textContent = record.state === 'confirmed' ? 'Operación confirmada'
            : record.state === 'failed' ? 'Operación no realizada'
            : record.state === 'withdrawn' ? 'Solicitud retirada sin firma' : 'Solicitud pendiente';
        ui.operationText.textContent = `${label}${record.state === 'signing' ? ' · Revisa MetaMask.' : ''}`;
    }
    if (state) {
        ui.tokenBalance.textContent = formatMxDollarAmount(state.balance);
        ui.supply.textContent = `MX$ · Suministro: ${formatMxDollarAmount(state.supply)}`;
        ui.ethBalance.textContent = `${formatEth(state.ethBalance)} ETH de prueba disponibles`;
    } else {
        ui.tokenBalance.textContent = '—';
        ui.supply.textContent = 'MX$ · Suministro por consultar';
        ui.ethBalance.textContent = 'ETH de prueba: por consultar';
    }
    ui.status.textContent = record?.state === 'signing' ? 'Revisa la solicitud en MetaMask.' : busy ? 'Consultando…' : waiting ? 'Hay una operación pendiente.'
        : !state ? 'Datos por consultar.' : !connected ? 'Conecta MetaMask para continuar.'
        : state.paused === 1n ? 'Contrato pausado.' : state.minter === 1n ? 'Listo para emitir.' : 'Permiso de emisión por habilitar.';
}

async function rpc(method, params = []) {
    const response = await fetch('https://sepolia.base.org', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }), signal: AbortSignal.timeout(20000),
    });
    if (!response.ok) throw new Error('No se pudo consultar Base Sepolia.');
    const body = await response.json();
    if (body.error || !Object.hasOwn(body, 'result')) throw new Error(body.error?.message || 'Base Sepolia devolvió una respuesta incompleta.');
    return body.result;
}

async function refresh() {
    state = null;
    state = await session.readState();
}

async function refreshBalance() {
    if (!session || busy || balanceRefreshRunning || document.visibilityState === 'hidden'
        || ui.reviewDialog.open || ui.messageDialog.open) return;
    balanceRefreshRunning = true;
    const generation = balanceGeneration;
    const revision = session.revision;
    const isCurrent = () => generation === balanceGeneration && revision === session.revision && !busy;
    try {
        const nextState = await session.readState();
        if (isCurrent()) {
            state = nextState;
            render();
        }
    } catch {
        if (isCurrent()) {
            state = null;
            render();
        }
    } finally {
        balanceRefreshRunning = false;
    }
}

async function run(action) {
    if (busy) return;
    balanceGeneration++;
    busy = true;
    render();
    try { await action(); } catch (error) { showMessage(explainError(error)); }
    finally { busy = false; render(); }
}

function invalidateConnection() {
    balanceGeneration++;
    connected = false;
    session?.invalidate();
    ui.reviewDialog.close();
    render();
}

async function chooseProvider() {
    window.dispatchEvent(new Event('eip6963:requestProvider'));
    await new Promise(resolve => setTimeout(resolve, 150));
    if (providerChoices.size > 1) throw new Error('Hay más de una extensión MetaMask. Deja activa la de tu cuenta de prueba.');
    let selected = [...providerChoices.values()][0];
    if (!selected && window.ethereum?.isMetaMask && !window.ethereum?.isCoinbaseWallet) selected = window.ethereum;
    if (!selected) throw new Error('Abre esta página en el navegador donde instalaste MetaMask.');
    if (provider !== selected) {
        for (const name of ['accountsChanged', 'chainChanged', 'disconnect']) {
            provider?.removeListener?.(name, invalidateConnection);
            selected.on?.(name, invalidateConnection);
        }
        provider = selected;
    }
}

async function checkOperation() {
    clearTimeout(pollTimer);
    const before = session.record();
    const record = await session.check();
    if (record?.state === 'pending') {
        scheduleCheck();
    } else {
        await refresh();
        if (before?.state === 'pending' && record?.state === 'confirmed') {
            showMessage(record.kind === 'grant' ? 'Emisión habilitada. Ya puedes elegir cuántos MX$ de prueba crear.'
                : `Se crearon ${formatMxDollarAmount(BigInt(record.amount))} MX$ de prueba en tu billetera.`);
        } else if (record?.state === 'failed') showMessage('La operación falló en la red. No se aplicó el cambio; la comisión de red sí puede haberse cobrado.');
    }
}

function scheduleCheck() {
    clearTimeout(pollTimer);
    pollTimer = setTimeout(() => {
        if (busy) { scheduleCheck(); return; }
        void run(checkOperation);
    }, 5000);
}

ui.connect.addEventListener('click', () => void run(async () => {
    connected = false;
    session.invalidate();
    await chooseProvider();
    await provider.request({ method: 'eth_requestAccounts' });
    const chain = await provider.request({ method: 'eth_chainId' });
    if (BigInt(chain) !== BigInt(CHAIN_ID)) await provider.request({ method: 'wallet_switchEthereumChain', params: [{ chainId: CHAIN_ID }] });
    const version = session.revision;
    await session.currentTransaction({ kind: 'grant' });
    await refresh();
    await session.currentTransaction({ kind: 'grant' });
    if (version !== session.revision) throw new Error('La conexión cambió. Vuelve a conectar MetaMask.');
    connected = true;
    if (session.record()?.state === 'pending') await checkOperation();
}));

async function review(kind) {
    const operation = await session.review(kind, ui.amount.value);
    showReview(operation);
}

function showReview(operation) {
    const { kind } = operation;
    ui.reviewTitle.textContent = kind === 'grant' ? 'Habilitar emisión' : 'Revisa la emisión';
    ui.reviewAccountLabel.textContent = kind === 'grant' ? 'Cuenta emisora' : 'Billetera que recibirá los tokens';
    ui.reviewOperation.textContent = kind === 'grant' ? 'Autorizar esta cuenta para crear MX$ de prueba' : `${formatMxDollarAmount(BigInt(operation.amount))} MX$ de prueba`;
    ui.reviewDescription.textContent = kind === 'grant' ? 'Este permiso permite emitir tokens. Esta operación todavía no crea MX$.' : 'Los tokens se añadirán al suministro y llegarán a tu billetera administradora.';
    ui.reviewDialog.showModal();
}

ui.grant.addEventListener('click', () => void run(() => review('grant')));
ui.reviewMint.addEventListener('click', () => void run(() => review('mint')));
ui.send.addEventListener('click', () => void run(async () => {
    ui.reviewDialog.close();
    await session.send();
    await checkOperation();
}));
ui.amount.addEventListener('input', () => { if (session) session.prepared = null; });
ui.check.addEventListener('click', () => void run(checkOperation));
ui.recover.addEventListener('click', () => void run(async () => {
    const record = await session.recover(ui.recoveryHash.value.trim());
    await refresh();
    showMessage(record.state === 'confirmed' ? 'Operación confirmada y recuperada.'
        : record.state === 'cancelled' ? 'Cancelación confirmada. Puedes revisar una nueva solicitud.' : 'La operación falló. Puedes revisar una nueva solicitud.');
}));
ui.cancelReview.addEventListener('click', () => { session.prepared = null; ui.reviewDialog.close(); });
ui.reviewDialog.addEventListener('cancel', () => { session.prepared = null; });
ui.closeMessage.addEventListener('click', () => ui.messageDialog.close());
window.addEventListener('storage', event => {
    if (event.key !== session?.storageKey && event.key !== null) return;
    session?.invalidate();
    ui.reviewDialog.close();
    render();
    if (!busy && session) void run(checkOperation);
});
window.addEventListener('focus', () => void refreshBalance());
document.addEventListener('visibilitychange', () => {
    balanceGeneration++;
    if (document.visibilityState !== 'hidden') void refreshBalance();
});

await run(async () => {
    const response = await fetch('/artifact.json', { cache: 'no-store' });
    if (!response.ok) throw new Error('No se pudo cargar el contrato compilado.');
    const artifact = validateArtifact(await response.json());
    const configuration = await fetch('/deployment-config.json', { cache: 'no-store' });
    if (!configuration.ok) throw new Error('No se pudo cargar la configuración del despliegue.');
    const deployment = await resolveDeploymentConfig({ config: await configuration.json(), storage: localStorage, rpc, artifact });
    const contractAddress = deployment.contractAddress;
    ui.reviewContract.textContent = contractAddress;
    ui.contractLink.href = `https://sepolia.basescan.org/address/${contractAddress}`;
    ui.contractLink.hidden = false;
    session = new IssuanceSession({
        rpc, wallet: () => provider, artifact, storage: localStorage, contractAddress,
        withLock: async action => {
            if (!navigator.locks) throw new Error('Utiliza una versión actual de Edge o Chrome.');
            return navigator.locks.request(issuanceStorageKey(contractAddress), { ifAvailable: true }, lock => {
                if (!lock) throw new Error('Hay una operación abierta en otra pestaña.');
                return action();
            });
        },
    });
    await refresh();
    if (session.record()?.state === 'pending') await checkOperation();
});
setInterval(() => void refreshBalance(), 15000);
