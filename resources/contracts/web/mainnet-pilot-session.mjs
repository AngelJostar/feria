import { ADMIN_ADDRESS, CHAIN_ID, INITIAL_MINT, INITIAL_MINT_UNITS, PILOT_STORAGE_KEY, formatEth,
    makeDeploymentTransaction, validateDeploymentReceipt, validateMainnetArtifact, validateMainnetConfig } from './mainnet-deployment.mjs';
import { contractReadData, formatMxDollarAmount, makeIssuanceTransaction, validateCancellationReceipt,
    validateContractAddress, validateIssuanceReceipt } from './mainnet-issuance-contract.mjs';
import { validateSponsoredIssuanceReceipt } from './mainnet-sponsored-receipt.mjs';

const quantityPattern = /^0x[0-9a-f]+(?![\s\S])/i;
const hashPattern = /^0x[0-9a-f]{64}(?![\s\S])/i;
const zeroTopic = `0x${'0'.repeat(64)}`;
const transferTopic = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
const kinds = ['deploy', 'grant', 'mint'];
const walletReadMethods = new Set(['eth_accounts', 'eth_chainId', 'eth_estimateGas', 'eth_getTransactionCount']);
const historyRangeSize = 5000;

function quantity(value) {
    if (typeof value !== 'string' || value.length > 66 || !quantityPattern.test(value)) throw new Error('La red devolvió una cantidad no válida.');
    return BigInt(value);
}

function nonce(value) {
    if (typeof value === 'number' && Number.isSafeInteger(value) && value >= 0) return `0x${BigInt(value).toString(16)}`;
    return `0x${quantity(value).toString(16)}`;
}

function same(value, expected) {
    return typeof value === 'string' && typeof expected === 'string' && value.toLowerCase() === expected.toLowerCase();
}

function encodedString(value) {
    const bytes = [...new TextEncoder().encode(value)].map(byte => byte.toString(16).padStart(2, '0')).join('');
    return `0x${(32).toString(16).padStart(64, '0')}${value.length.toString(16).padStart(64, '0')}${bytes.padEnd(64, '0')}`;
}

export class MainnetPilotSession {
    constructor({ rpc, wallet, artifact, config, storage, withLock, onChange = () => {}, onWalletWait = () => {}, readTimeoutMs = 25000,
        readBudgetMs = 60000, timers = {
            setTimeout: (...args) => globalThis.setTimeout(...args),
            clearTimeout: (...args) => globalThis.clearTimeout(...args),
        } }) {
        this.artifact = validateMainnetArtifact(artifact);
        this.config = validateMainnetConfig(config);
        if (typeof rpc !== 'function' || typeof wallet !== 'function' || typeof withLock !== 'function'
            || typeof storage?.getItem !== 'function' || typeof storage?.setItem !== 'function') throw new Error('El piloto necesita una conexión y almacenamiento seguros.');
        if (!Number.isSafeInteger(readTimeoutMs) || readTimeoutMs <= 0 || readTimeoutMs > 25000
            || !Number.isSafeInteger(readBudgetMs) || readBudgetMs <= 0 || readBudgetMs > 60000
            || typeof timers?.setTimeout !== 'function' || typeof timers?.clearTimeout !== 'function') {
            throw new Error('Los límites de consulta Mainnet no son válidos.');
        }
        this.rpc = rpc;
        this.wallet = wallet;
        this.storage = storage;
        this.withLock = withLock;
        this.onChange = onChange;
        this.onWalletWait = onWalletWait;
        this.readTimeoutMs = readTimeoutMs;
        this.readBudgetMs = readBudgetMs;
        this.timers = timers;
        this.readController = new AbortController();
        this.revision = 0;
        this.prepared = null;
        this.state = null;
        this.connected = false;
        this.destroyed = false;
        this.provider = null;
        this.listener = () => this.invalidate();
    }

    notify() { this.onChange({ connected: this.connected, state: this.state }); }

    invalidate(reason = new Error('La cuenta o la red cambió. Vuelve a revisar la operación.')) {
        const controller = this.readController;
        this.revision++;
        this.readController = new AbortController();
        this.prepared = null;
        this.state = null;
        this.connected = false;
        controller.abort(reason);
        this.notify();
    }

    destroy() {
        this.destroyed = true;
        for (const event of ['accountsChanged', 'chainChanged', 'disconnect']) this.provider?.removeListener?.(event, this.listener);
        this.provider = null;
        this.invalidate();
    }

    assertRevision(revision) {
        if (this.destroyed || revision !== this.revision) throw new Error('La cuenta o la red cambió. Vuelve a revisar la operación.');
    }

    read(action, revision, timeoutMs = 0, timeoutMessage = 'La consulta de Base Mainnet tardó demasiado. Intenta actualizar.') {
        this.assertRevision(revision);
        const signal = this.readController.signal;
        return new Promise((resolve, reject) => {
            let settled = false, timer;
            const finish = (callback, value) => {
                if (settled) return;
                settled = true;
                if (timer !== undefined) this.timers.clearTimeout(timer);
                signal.removeEventListener('abort', aborted);
                callback(value);
            };
            const aborted = () => finish(reject, signal.reason);
            signal.addEventListener('abort', aborted, { once: true });
            if (timeoutMs > 0) {
                timer = this.timers.setTimeout(() => {
                    const error = Object.assign(new Error(timeoutMessage), { code: 'MAINNET_READ_TIMEOUT' });
                    finish(reject, error);
                    if (revision === this.revision) this.invalidate(error);
                }, timeoutMs);
            }
            Promise.resolve().then(() => {
                this.assertRevision(revision);
                return action(signal);
            }).then(value => {
                try { this.assertRevision(revision); finish(resolve, value); }
                catch (error) { finish(reject, error); }
            }, error => {
                finish(reject, error);
                if (revision === this.revision) this.invalidate(error);
            });
        });
    }

    publicRead(method, params = [], revision = this.revision) {
        return this.read(signal => this.rpc(method, params, { signal }), revision);
    }

    walletRead(provider, method, params = [], revision = this.revision) {
        if (!walletReadMethods.has(method)) throw new Error('Esta consulta no puede solicitar permisos ni enviar transacciones.');
        return this.read(() => provider.request({ method, ...(params.length ? { params } : {}) }), revision, this.readTimeoutMs,
            'MetaMask tardó demasiado en responder a la consulta. Revisa la billetera e intenta nuevamente.');
    }

    async waitForWallet(provider, request) {
        this.onWalletWait(true);
        try { return await provider.request(request); }
        finally { this.onWalletWait(false); }
    }

    observeWallet() {
        if (this.destroyed) throw new Error('Esta sesión ya está cerrada.');
        const provider = this.wallet();
        if (typeof provider?.request !== 'function') throw new Error('Conecta MetaMask antes de continuar.');
        if (provider !== this.provider) {
            for (const event of ['accountsChanged', 'chainChanged', 'disconnect']) this.provider?.removeListener?.(event, this.listener);
            this.provider = provider;
            for (const event of ['accountsChanged', 'chainChanged', 'disconnect']) provider.on?.(event, this.listener);
            this.invalidate();
        }
        return provider;
    }

    journal() {
        const raw = this.storage.getItem(PILOT_STORAGE_KEY);
        if (!raw) return { version: 1, chainId: CHAIN_ID, adminAddress: ADMIN_ADDRESS.toLowerCase(), operations: {}, latestKind: null };
        let journal;
        try { journal = JSON.parse(raw); } catch { throw new Error('No se pudo leer la operación Mainnet anterior. Revisa MetaMask.'); }
        if (!journal || journal.version !== 1 || journal.chainId !== CHAIN_ID || journal.adminAddress !== ADMIN_ADDRESS.toLowerCase()
            || !journal.operations || typeof journal.operations !== 'object' || Array.isArray(journal.operations)
            || Object.keys(journal.operations).some(kind => !kinds.includes(kind))
            || !kinds.includes(journal.latestKind) || !journal.operations[journal.latestKind]) throw new Error('El registro no corresponde a este piloto Mainnet.');
        for (const [kind, record] of Object.entries(journal.operations)) {
            if (!record || record.kind !== kind || !['signing', 'pending', 'confirmed', 'failed', 'cancelled'].includes(record.state)
                || typeof record.id !== 'string' || !record.id || typeof record.nonce !== 'string'
                || !quantityPattern.test(record.nonce) || record.nonce.length > 66 || record.chainId !== CHAIN_ID
                || (['pending', 'confirmed', 'failed'].includes(record.state) && !hashPattern.test(record.hash ?? ''))
                || (record.walletHash !== undefined && !same(record.walletHash, record.hash))) throw new Error('No se pudo validar la operación Mainnet registrada.');
            if (kind === 'deploy') {
                if (record.state === 'confirmed') {
                    validateContractAddress(record.contractAddress);
                    if (!Number.isSafeInteger(record.deploymentBlock) || record.deploymentBlock <= 0) throw new Error('Falta el bloque del despliegue Mainnet confirmado.');
                }
            } else {
                makeIssuanceTransaction({ ...record, account: ADMIN_ADDRESS, chainId: CHAIN_ID });
                const expectedContract = this.config.contractAddress || journal.operations.deploy?.contractAddress;
                if (!same(record.contractAddress, expectedContract)) throw new Error('La operación registrada pertenece a otro contrato Mainnet.');
            }
        }
        return journal;
    }

    record() {
        const journal = this.journal();
        return journal.latestKind ? journal.operations[journal.latestKind] : null;
    }

    journalStamp() {
        this.journal();
        return this.storage.getItem(PILOT_STORAGE_KEY);
    }

    assertJournal(stamp) {
        if (this.storage.getItem(PILOT_STORAGE_KEY) !== stamp) {
            throw new Error('El registro Mainnet cambió durante la operación. Actualiza y comprueba su estado antes de continuar.');
        }
    }

    saveRecord(record) {
        const journal = this.journal();
        journal.operations[record.kind] = record;
        journal.latestKind = record.kind;
        this.storage.setItem(PILOT_STORAGE_KEY, JSON.stringify(journal));
    }

    assertAvailable() {
        if (Object.values(this.journal().operations).some(record => ['signing', 'pending'].includes(record.state))) {
            throw new Error('Hay una operación Mainnet pendiente. Comprueba o recupera su confirmación antes de continuar.');
        }
    }

    deployment() {
        const deployed = this.journal().operations.deploy;
        const recorded = deployed?.state === 'confirmed' ? { contractAddress: deployed.contractAddress.toLowerCase(), deploymentBlock: deployed.deploymentBlock } : null;
        const configured = this.config.contractAddress ? { contractAddress: this.config.contractAddress, deploymentBlock: this.config.deploymentBlock } : null;
        if (configured && recorded && (configured.contractAddress !== recorded.contractAddress || configured.deploymentBlock !== recorded.deploymentBlock)) {
            throw new Error('El contrato configurado no coincide con el despliegue registrado.');
        }
        return configured || recorded;
    }

    async assertRpcChain(revision = this.revision) {
        if (quantity(await this.publicRead('eth_chainId', [], revision)) !== BigInt(CHAIN_ID)) throw new Error('La consulta no corresponde a Base Mainnet (8453).');
    }

    async verifyWallet(expectedRevision = null) {
        const provider = this.observeWallet();
        const revision = expectedRevision ?? this.revision;
        const [accounts, chainId] = await Promise.all([
            this.walletRead(provider, 'eth_accounts', [], revision), this.walletRead(provider, 'eth_chainId', [], revision),
        ]);
        makeDeploymentTransaction(this.artifact, Array.isArray(accounts) ? accounts[0] : undefined, chainId);
        this.assertRevision(revision);
        if (provider !== this.wallet()) throw new Error('La billetera seleccionada cambió. Vuelve a conectar.');
        return provider;
    }

    async connect() {
        const provider = this.observeWallet();
        await this.waitForWallet(provider, { method: 'eth_requestAccounts' });
        await this.verifyWallet();
        const revision = this.revision;
        const state = await this.refresh();
        await this.verifyWallet(revision);
        this.assertRevision(revision);
        this.connected = true;
        this.notify();
        return state;
    }

    async switchNetwork() {
        const provider = this.observeWallet();
        this.invalidate();
        await this.waitForWallet(provider, { method: 'wallet_switchEthereumChain', params: [{ chainId: CHAIN_ID }] });
        if (quantity(await this.walletRead(provider, 'eth_chainId')) !== BigInt(CHAIN_ID)) throw new Error('Selecciona Base Mainnet (8453).');
        return 8453;
    }

    async contractState(contractAddress, block, revision = this.revision) {
        const reads = ['admin', 'decimals', 'supply', 'balance', 'minter', 'paused'];
        const [code, name, symbol, ...words] = await Promise.all([
            this.publicRead('eth_getCode', [contractAddress, block], revision),
            this.publicRead('eth_call', [{ to: contractAddress, data: '0x06fdde03' }, block], revision),
            this.publicRead('eth_call', [{ to: contractAddress, data: '0x95d89b41' }, block], revision),
            ...reads.map(kind => this.publicRead('eth_call', [{ to: contractAddress, data: contractReadData(kind) }, block], revision)),
        ]);
        if (!same(code, this.artifact.deployedBytecode) || !same(name, encodedString('Feria MX$')) || !same(symbol, encodedString('MX$'))
            || words.some(word => typeof word !== 'string' || !hashPattern.test(word))) throw new Error('El contrato publicado no coincide con MX$ Mainnet.');
        const state = Object.fromEntries(reads.map((kind, index) => [kind, BigInt(words[index])]));
        if (state.admin !== BigInt(ADMIN_ADDRESS) || state.decimals !== 6n || ![0n, 1n].includes(state.minter) || ![0n, 1n].includes(state.paused)
            || state.balance > state.supply) throw new Error('Los datos o el administrador de MX$ cambiaron.');
        return state;
    }

    async wasEverMinted(deployment, block, revision = this.revision) {
        const end = Number(quantity(block));
        if (!Number.isSafeInteger(end) || end < deployment.deploymentBlock) throw new Error('El bloque del contrato Mainnet no es válido.');
        for (let from = deployment.deploymentBlock; from <= end; from += historyRangeSize) {
            const to = Math.min(from + historyRangeSize - 1, end);
            const logs = await this.publicRead('eth_getLogs', [{ address: deployment.contractAddress,
                fromBlock: `0x${from.toString(16)}`, toBlock: `0x${to.toString(16)}`, topics: [transferTopic, zeroTopic] }], revision);
            if (!Array.isArray(logs)) throw new Error('No se pudo comprobar el historial de emisión Mainnet.');
            for (const log of logs) {
                if (!same(log?.address, deployment.contractAddress) || log.removed !== false || !hashPattern.test(log.transactionHash ?? '')
                    || !hashPattern.test(log.blockHash ?? '') || !Array.isArray(log.topics) || log.topics.length !== 3
                    || !same(log.topics[0], transferTopic) || !same(log.topics[1], zeroTopic) || !hashPattern.test(log.topics[2])
                    || !hashPattern.test(log.data ?? '') || quantity(log.blockNumber) < BigInt(from) || quantity(log.blockNumber) > BigInt(to)) {
                    throw new Error('El historial de emisión Mainnet contiene datos incompletos.');
                }
                if (BigInt(log.data) > 0n) return true;
            }
        }
        return false;
    }

    chainState(revision = this.revision) {
        return this.read(() => this.readChainState(revision), revision, this.readBudgetMs);
    }

    async readChainState(revision) {
        await this.assertRpcChain(revision);
        const block = await this.publicRead('eth_blockNumber', [], revision);
        quantity(block);
        const ethBalance = quantity(await this.publicRead('eth_getBalance', [ADMIN_ADDRESS, block], revision));
        const deployment = this.deployment();
        if (!deployment) return { phase: 'deploy', block, ethBalance, contractAddress: null, deploymentBlock: null,
            supply: 0n, balance: 0n, minter: 0n, paused: 0n };
        const creationBlock = `0x${deployment.deploymentBlock.toString(16)}`;
        const previousBlock = `0x${(deployment.deploymentBlock - 1).toString(16)}`;
        const [creationCode, previousCode] = await Promise.all([
            this.publicRead('eth_getCode', [deployment.contractAddress, creationBlock], revision),
            this.publicRead('eth_getCode', [deployment.contractAddress, previousBlock], revision),
        ]);
        if (!same(creationCode, this.artifact.deployedBytecode) || previousCode !== '0x') {
            throw new Error('El bloque configurado no corresponde a la creación del contrato MX$ Mainnet.');
        }
        const state = await this.contractState(deployment.contractAddress, block, revision);
        const minted = state.supply > 0n || this.journal().operations.mint?.state === 'confirmed' || await this.wasEverMinted(deployment, block, revision);
        return { ...state, ...deployment, block, ethBalance, phase: minted ? 'complete' : state.minter === 1n ? 'mint' : 'grant' };
    }

    async refresh() {
        const revision = this.revision;
        const stamp = this.journalStamp();
        const state = await this.chainState(revision);
        this.assertRevision(revision);
        this.assertJournal(stamp);
        this.state = Object.freeze({ phase: state.phase, contractAddress: state.contractAddress, deploymentBlock: state.deploymentBlock,
            supply: formatMxDollarAmount(state.supply), treasuryBalance: formatMxDollarAmount(state.balance), ethBalance: formatEth(state.ethBalance),
            minter: state.minter === 1n, paused: state.paused === 1n });
        this.notify();
        return this.state;
    }

    operation(kind, state) {
        if (!kinds.includes(kind) || state.phase !== kind) throw new Error('Este paso ya se completó o todavía no está disponible. Actualiza el piloto.');
        if (kind === 'mint' && (state.supply !== 0n || state.balance !== 0n || state.paused !== 0n || state.minter !== 1n)) {
            throw new Error('La emisión inicial requiere suministro cero, permiso activo y contrato sin pausa.');
        }
        return kind === 'deploy' ? { kind } : { kind, contractAddress: state.contractAddress, ...(kind === 'mint' ? { amount: INITIAL_MINT_UNITS } : {}) };
    }

    transaction(operation) {
        return operation.kind === 'deploy' ? makeDeploymentTransaction(this.artifact, ADMIN_ADDRESS, CHAIN_ID)
            : makeIssuanceTransaction({ ...operation, account: ADMIN_ADDRESS, chainId: CHAIN_ID });
    }

    async simulate(operation, provider, revision = this.revision) {
        const { chainId, ...transaction } = this.transaction(operation);
        return nonce(await this.walletRead(provider, 'eth_estimateGas', [transaction], revision));
    }

    async review(kind) {
        this.prepared = null;
        this.assertAvailable();
        const stamp = this.journalStamp();
        const provider = await this.verifyWallet();
        const revision = this.revision;
        const state = await this.chainState(revision);
        const operation = this.operation(kind, state);
        const needsFunding = state.ethBalance === 0n;
        const gasEstimate = needsFunding ? null : await this.simulate(operation, provider, revision);
        await this.verifyWallet(revision);
        this.assertRevision(revision);
        this.assertJournal(stamp);
        this.assertAvailable();
        this.prepared = Object.freeze({ ...operation, revision, journalStamp: stamp });
        return Object.freeze({ kind, chainId: 8453, network: 'Base Mainnet', adminAddress: ADMIN_ADDRESS,
            contractAddress: state.contractAddress, amount: kind === 'mint' ? INITIAL_MINT : null, needsFunding, gasEstimate });
    }

    async send() {
        const prepared = this.prepared;
        this.prepared = null;
        if (!prepared) throw new Error('Revisa la operación antes de continuar a MetaMask.');
        this.assertRevision(prepared.revision);
        return this.withLock(async () => {
            this.assertAvailable();
            this.assertJournal(prepared.journalStamp);
            const provider = await this.verifyWallet(prepared.revision);
            this.assertRevision(prepared.revision);
            const state = await this.chainState(prepared.revision);
            const operation = this.operation(prepared.kind, state);
            if (prepared.contractAddress !== operation.contractAddress) throw new Error('El contrato cambió después de revisar.');
            if (state.ethBalance === 0n) throw new Error('Necesitas ETH en Base Mainnet para pagar la comisión.');
            await this.simulate(operation, provider, prepared.revision);
            const transactionNonce = nonce(await this.walletRead(provider, 'eth_getTransactionCount', [ADMIN_ADDRESS, 'pending'], prepared.revision));
            await this.verifyWallet(prepared.revision);
            this.assertRevision(prepared.revision);
            this.assertJournal(prepared.journalStamp);
            this.assertAvailable();
            const record = { ...operation, id: crypto.randomUUID(), state: 'signing', nonce: transactionNonce,
                chainId: CHAIN_ID, createdAt: new Date().toISOString() };
            this.saveRecord(record);
            const signingStamp = this.journalStamp();
            try {
                const hash = await this.waitForWallet(provider, { method: 'eth_sendTransaction', params: [{ ...this.transaction(operation), nonce: transactionNonce }] });
                if (typeof hash !== 'string' || !hashPattern.test(hash)) throw new Error('MetaMask no devolvió un hash válido. Revisa su actividad antes de continuar.');
                this.assertJournal(signingStamp);
                this.saveRecord({ ...record, state: 'pending', hash, walletHash: hash });
                return this.record();
            } catch (error) {
                if (error?.code === 4001) {
                    this.assertJournal(signingStamp);
                    this.saveRecord({ ...record, state: 'cancelled' });
                }
                throw error;
            }
        });
    }

    canonicalReceipt(record, hash, revision = this.revision) {
        return this.read(() => this.readCanonicalReceipt(record, hash, revision), revision, this.readBudgetMs);
    }

    async readCanonicalReceipt(record, hash, revision) {
        await this.assertRpcChain(revision);
        const receipt = await this.publicRead('eth_getTransactionReceipt', [hash], revision);
        if (!receipt) return null;
        const transaction = await this.publicRead('eth_getTransactionByHash', [hash], revision);
        if (!same(receipt.transactionHash, hash) || !same(transaction?.hash, hash) || !hashPattern.test(receipt.blockHash ?? '')
            || quantity(receipt.blockNumber) === 0n || !same(transaction.blockHash, receipt.blockHash)
            || quantity(transaction.blockNumber) !== quantity(receipt.blockNumber) || quantity(transaction.chainId) !== BigInt(CHAIN_ID)) {
            throw new Error('La confirmación no corresponde a la operación Mainnet registrada.');
        }
        const block = await this.publicRead('eth_getBlockByNumber', [receipt.blockNumber, false], revision);
        if (!same(block?.hash, receipt.blockHash)) throw new Error('El bloque de confirmación cambió. Vuelve a comprobar.');
        const candidate = { ...record, hash };
        let state;
        if (record.kind === 'deploy') {
            const expected = this.transaction(record);
            if (!same(transaction.from, ADMIN_ADDRESS) || !same(receipt.from, ADMIN_ADDRESS) || transaction.to !== null || receipt.to !== null
                || quantity(transaction.value) !== 0n || quantity(transaction.nonce) !== quantity(record.nonce)
                || !same(transaction.input, expected.data) || !['0x0', '0x1'].includes(receipt.status)) {
                try { state = validateCancellationReceipt({ record: candidate, receipt, transaction }); }
                catch { throw new Error('La transacción no contiene el despliegue Mainnet revisado.'); }
            } else if (receipt.status === '0x0') state = 'failed';
            else {
                const contractAddress = validateContractAddress(validateDeploymentReceipt(receipt, transaction, this.artifact));
                const initial = await this.contractState(contractAddress, receipt.blockNumber, revision);
                if (initial.supply !== 0n || initial.balance !== 0n || initial.minter !== 0n || initial.paused !== 0n) throw new Error('El despliegue debe empezar sin suministro ni permiso de emisión.');
                const deploymentBlock = Number(quantity(receipt.blockNumber));
                if (!Number.isSafeInteger(deploymentBlock)) throw new Error('El bloque de despliegue no es válido.');
                return { ...candidate, state: 'confirmed', contractAddress, deploymentBlock };
            }
        } else {
            if (receipt.status === '0x1' && Array.isArray(receipt.logs)) {
                for (const log of receipt.logs.filter(log => same(log?.address, record.contractAddress))) {
                    if (log.removed !== false || !same(log.transactionHash, hash) || !same(log.blockHash, receipt.blockHash)
                        || quantity(log.blockNumber) !== quantity(receipt.blockNumber)) throw new Error('El evento MX$ no pertenece al recibo confirmado.');
                }
            }
            try { state = validateIssuanceReceipt({ record: candidate, receipt, transaction, contractAddress: record.contractAddress }); }
            catch (error) {
                try { state = validateCancellationReceipt({ record: candidate, receipt, transaction }); }
                catch {
                    if (!record.walletHash || !same(record.walletHash, hash)) throw error;
                    state = validateSponsoredIssuanceReceipt({ record: candidate, receipt, transaction, walletHash: record.walletHash, contractAddress: record.contractAddress });
                }
            }
            await this.contractState(record.contractAddress, receipt.blockNumber, revision);
        }
        return { ...candidate, state };
    }

    async check() {
        const revision = this.revision;
        return this.withLock(async () => {
            this.assertRevision(revision);
            const record = this.record();
            if (!record || record.state !== 'pending') return record;
            const stamp = this.journalStamp();
            const result = await this.canonicalReceipt(record, record.hash, revision);
            this.assertRevision(revision);
            this.assertJournal(stamp);
            if (result) this.saveRecord(result);
            return result || record;
        });
    }

    async recover(hash) {
        if (typeof hash !== 'string' || !hashPattern.test(hash)) throw new Error('Pega el hash completo de la transacción Mainnet.');
        const revision = this.revision;
        return this.withLock(async () => {
            this.assertRevision(revision);
            const record = this.record();
            if (!record || !['signing', 'pending'].includes(record.state)) throw new Error('No hay una operación Mainnet pendiente que recuperar.');
            const stamp = this.journalStamp();
            const result = await this.canonicalReceipt(record, hash, revision);
            this.assertRevision(revision);
            this.assertJournal(stamp);
            if (!result) throw new Error('La transacción todavía no está confirmada.');
            if (result.walletHash && !same(result.walletHash, result.hash)) delete result.walletHash;
            this.saveRecord(result);
            return result;
        });
    }
}
