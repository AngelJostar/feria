import { ADMIN_ADDRESS, CHAIN_ID, validateArtifact } from './deployment.mjs';
import { validateArtifact as validateMainnetArtifact } from './mainnet-deployment.mjs';
import { validateContractAddress, issuanceNetwork, assertMainnetReceiptBlock, contractReadData, makeIssuanceTransaction, parseMxDollarAmount, validateCancellationReceipt, validateIssuanceReceipt } from './issuance-contract.mjs';
import { validateSponsoredIssuanceReceipt } from './sponsored-receipt.mjs';

export const issuanceStorageKey = (contractAddress, chainId = CHAIN_ID) => `feria.mx-dollar.issuance.${issuanceNetwork(chainId).chainId}.${validateContractAddress(contractAddress, chainId)}.${ADMIN_ADDRESS.toLowerCase()}`;
export const unsignedTransferArchiveKey = (storageKey, recordId) => `${storageKey}.withdrawn.${encodeURIComponent(recordId)}`;
const hashPattern = /^0x[0-9a-f]{64}$/i;
const quantityPattern = /^0x[0-9a-f]+$/i;
const wordPattern = /^0x[0-9a-f]{64}$/i;

function normalizeWalletNonce(value) {
    if (typeof value === 'number' && Number.isSafeInteger(value) && value >= 0) {
        return `0x${BigInt(value).toString(16)}`;
    }
    if (typeof value === 'string' && value.length <= 66 && value.trim() === value && quantityPattern.test(value)) {
        return `0x${BigInt(value).toString(16)}`;
    }
    throw new Error('No se pudo consultar el número de transacción.');
}

export class IssuanceSession {
    constructor({ rpc, wallet, artifact, storage, withLock, contractAddress, chainId = CHAIN_ID }) {
        this.network = issuanceNetwork(chainId);
        this.chainId = this.network.chainId;
        this.contractAddress = validateContractAddress(contractAddress, this.chainId);
        this.storageKey = issuanceStorageKey(this.contractAddress, this.chainId);
        this.rpc = rpc;
        this.wallet = wallet;
        this.artifact = (this.network.testnet ? validateArtifact : validateMainnetArtifact)(artifact);
        this.storage = storage;
        this.withLock = withLock;
        this.revision = 0;
        this.prepared = null;
    }

    invalidate() {
        this.revision++;
        this.prepared = null;
    }

    record() {
        const raw = this.storage.getItem(this.storageKey);
        if (!raw) return null;
        const record = JSON.parse(raw);
        if (!record || record.contractAddress !== this.contractAddress || record.chainId !== this.chainId
            || !['signing', 'pending', 'confirmed', 'failed', 'cancelled', 'withdrawn'].includes(record.state)
            || typeof record.id !== 'string' || !record.id || !quantityPattern.test(record.nonce ?? '')
            || (['pending', 'confirmed', 'failed'].includes(record.state) && !hashPattern.test(record.hash ?? ''))
            || (record.walletHash !== undefined && (!hashPattern.test(record.walletHash)
                || typeof record.hash !== 'string' || record.walletHash.toLowerCase() !== record.hash.toLowerCase()))) {
            throw new Error('No se pudo leer la solicitud anterior. Revisa la actividad de MetaMask.');
        }
        makeIssuanceTransaction({ ...record, account: ADMIN_ADDRESS, chainId: this.chainId, contractAddress: this.contractAddress }, this.chainId);
        if (record.state === 'withdrawn') {
            const withdrawal = record.withdrawal;
            const archiveKey = unsignedTransferArchiveKey(this.storageKey, record.id);
            const archive = JSON.parse(this.storage.getItem(archiveKey) ?? 'null');
            const original = { ...record, state: 'signing' };
            delete original.withdrawal;
            if (record.kind !== 'transfer' || Object.hasOwn(record, 'hash') || Object.hasOwn(record, 'walletHash')
                || withdrawal?.confirmedUnsigned !== true || withdrawal.reason !== 'user-declared-unsigned'
                || withdrawal.archiveKey !== archiveKey || typeof withdrawal.withdrawnAt !== 'string'
                || !Number.isFinite(Date.parse(withdrawal.withdrawnAt))
                || !archive || JSON.stringify(archive.record) !== JSON.stringify(original)
                || JSON.stringify(archive.withdrawal) !== JSON.stringify(withdrawal)) {
                throw new Error('No se pudo verificar el registro de la solicitud retirada. Conserva su historial antes de continuar.');
            }
        }
        return record;
    }

    save(record) {
        this.storage.setItem(this.storageKey, JSON.stringify({ ...record, contractAddress: this.contractAddress, chainId: this.chainId }));
    }

    assertAvailable() {
        if (['signing', 'pending'].includes(this.record()?.state)) {
            throw new Error('Ya existe una solicitud pendiente. Comprueba su confirmación antes de crear otra.');
        }
    }

    async assertRpcChain() {
        const chain = await this.rpc('eth_chainId');
        if (typeof chain !== 'string' || !quantityPattern.test(chain) || BigInt(chain) !== BigInt(this.chainId)) {
            throw new Error(`La conexión de consulta no corresponde a ${this.network.label}.`);
        }
    }

    async currentTransaction(operation) {
        const version = this.revision;
        const wallet = this.wallet();
        if (!wallet) throw new Error('Conecta MetaMask antes de continuar.');
        const [accounts, chainId] = await Promise.all([
            wallet.request({ method: 'eth_accounts' }), wallet.request({ method: 'eth_chainId' }),
        ]);
        const transaction = makeIssuanceTransaction({ ...operation, account: accounts?.[0], chainId, contractAddress: this.contractAddress }, this.chainId);
        if (version !== this.revision) throw new Error('La cuenta o la red cambió. Vuelve a conectar MetaMask.');
        return transaction;
    }

    readKinds() {
        return ['admin', 'decimals', 'supply', 'balance', 'minter', 'paused'];
    }

    async readState(blockNumber) {
        await this.assertRpcChain();
        const block = blockNumber ?? await this.rpc('eth_blockNumber');
        if (!quantityPattern.test(block ?? '')) throw new Error(`${this.network.label} devolvió un bloque no válido.`);
        const kinds = this.readKinds();
        const [code, ethBalance, ...values] = await Promise.all([
            this.rpc('eth_getCode', [this.contractAddress, block]),
            this.rpc('eth_getBalance', [ADMIN_ADDRESS, block]),
            ...kinds.map(kind => this.rpc('eth_call', [{ to: this.contractAddress, data: contractReadData(kind) }, block])),
        ]);
        if (typeof code !== 'string' || code.toLowerCase() !== this.artifact.deployedBytecode.toLowerCase()) {
            throw new Error('El código de MX$ publicado no coincide con el contrato preparado.');
        }
        if (values.some(value => typeof value !== 'string' || !wordPattern.test(value))
            || typeof ethBalance !== 'string' || !quantityPattern.test(ethBalance)) {
            throw new Error(`${this.network.label} devolvió datos incompletos del contrato.`);
        }
        const state = Object.fromEntries(kinds.map((kind, index) => [kind, BigInt(values[index])]));
        if (state.admin !== BigInt(ADMIN_ADDRESS) || state.decimals !== 6n
            || ![0n, 1n].includes(state.minter) || ![0n, 1n].includes(state.paused)
            || (Object.hasOwn(state, 'pauser') && ![0n, 1n].includes(state.pauser))) {
            throw new Error('Los datos del contrato o su administrador cambiaron. Revisa antes de continuar.');
        }
        return { ...state, ethBalance: BigInt(ethBalance) };
    }

    assertOperation(operation, state) {
        if (operation.kind === 'grant' && state.minter === 1n) throw new Error('La emisión ya está habilitada.');
        if (operation.kind === 'mint') {
            if (state.minter !== 1n) throw new Error('Primero habilita el permiso de emisión.');
            if (state.paused !== 0n) throw new Error('El contrato está pausado.');
            if (state.supply + BigInt(operation.amount) >= 2n ** 256n) throw new Error('La cantidad supera el suministro permitido por el contrato.');
        }
        if (state.ethBalance === 0n) throw new Error(this.network.testnet ? 'Necesitas ETH de prueba para la comisión.' : 'Necesitas ETH en Base Mainnet para la comisión.');
    }

    async simulate(transaction) {
        const { chainId, ...request } = transaction;
        await this.wallet().request({ method: 'eth_estimateGas', params: [request] });
    }

    prepareOperation(kind, rawAmount) {
        if (!['grant', 'mint'].includes(kind)) throw new Error('La operación de emisión no es válida.');
        return kind === 'mint' ? { kind, amount: parseMxDollarAmount(rawAmount.trim()).toString() } : { kind };
    }

    async review(kind, rawAmount = '', recipient) {
        this.prepared = null;
        this.assertAvailable();
        const version = this.revision;
        const operation = this.prepareOperation(kind, rawAmount, recipient);
        const transaction = await this.currentTransaction(operation);
        const state = await this.readState();
        this.assertOperation(operation, state);
        await this.simulate(transaction);
        await this.currentTransaction(operation);
        if (version !== this.revision) throw new Error('La conexión cambió durante la revisión. Vuelve a conectar.');
        this.assertAvailable();
        this.prepared = Object.freeze({ ...operation, revision: version });
        return this.prepared;
    }

    async send() {
        const operation = this.prepared;
        this.prepared = null;
        if (!operation || operation.retryId || operation.revision !== this.revision) throw new Error('Revisa nuevamente la operación antes de continuar.');
        return this.withLock(async () => {
            this.assertAvailable();
            const state = await this.readState();
            this.assertOperation(operation, state);
            let transaction = await this.currentTransaction(operation);
            await this.simulate(transaction);
            const nonce = normalizeWalletNonce(await this.wallet().request({ method: 'eth_getTransactionCount', params: [ADMIN_ADDRESS, 'pending'] }));
            transaction = await this.currentTransaction(operation);
            if (operation.revision !== this.revision) throw new Error('La cuenta o la red cambió. Vuelve a revisar.');
            const record = { id: crypto.randomUUID(), kind: operation.kind, nonce, state: 'signing', createdAt: new Date().toISOString(),
                contractAddress: this.contractAddress, chainId: this.chainId };
            if (operation.amount !== undefined) record.amount = operation.amount;
            if (operation.recipient !== undefined) record.recipient = operation.recipient;
            this.save(record);
            try {
                const hash = await this.wallet().request({ method: 'eth_sendTransaction', params: [{ ...transaction, nonce }] });
                if (typeof hash !== 'string' || !hashPattern.test(hash)) throw new Error('MetaMask no devolvió un hash válido. Revisa su actividad.');
                this.save({ ...record, hash, walletHash: hash, state: 'pending' });
                return this.record();
            } catch (error) {
                if (error?.code === 4001) this.save({ ...record, state: 'cancelled' });
                throw error;
            }
        });
    }

    async reviewRetry() {
        this.prepared = null;
        throw new Error('Revisa la solicitud original en MetaMask. No se repetirá una firma cuyo resultado todavía se desconoce.');
    }

    async verifyRecord(record, walletHash) {
        const version = this.revision;
        await this.assertRpcChain();
        const receipt = await this.rpc('eth_getTransactionReceipt', [record.hash]);
        if (!receipt) return null;
        const transaction = await this.rpc('eth_getTransactionByHash', [record.hash]);
        if (typeof receipt.blockNumber !== 'string' || !quantityPattern.test(receipt.blockNumber)) {
            throw new Error('La confirmación no contiene un bloque válido.');
        }
        if (!this.network.testnet) {
            assertMainnetReceiptBlock(receipt, transaction);
            const block = await this.rpc('eth_getBlockByNumber', [receipt.blockNumber, false]);
            if (typeof block?.number !== 'string' || !quantityPattern.test(block.number)
                || BigInt(block.number) !== BigInt(receipt.blockNumber)
                || typeof block.hash !== 'string' || !hashPattern.test(block.hash)
                || block.hash.toLowerCase() !== receipt.blockHash.toLowerCase()) {
                throw new Error('La confirmación no pertenece al bloque canónico de Base Mainnet.');
            }
        }
        let state;
        try { state = validateIssuanceReceipt({ record, receipt, transaction, contractAddress: this.contractAddress, expectedChainId: this.chainId }); }
        catch (error) {
            try { state = validateCancellationReceipt({ record, receipt, transaction, expectedChainId: this.chainId }); }
            catch {
                if (!walletHash) throw error;
                state = validateSponsoredIssuanceReceipt({ record, receipt, transaction, walletHash, contractAddress: this.contractAddress, expectedChainId: this.chainId });
            }
        }
        const code = await this.rpc('eth_getCode', [this.contractAddress, receipt.blockNumber]);
        if (typeof code !== 'string' || code.toLowerCase() !== this.artifact.deployedBytecode.toLowerCase()) {
            throw new Error('La confirmación no corresponde al código de MX$ esperado.');
        }
        if (version !== this.revision) throw new Error('La conexión cambió durante la comprobación. Actualiza antes de continuar.');
        return { ...record, state };
    }

    async check() {
        return this.withLock(async () => {
            const record = this.record();
            if (record?.state !== 'pending') return record;
            const result = await this.verifyRecord(record, record.walletHash ?? record.hash);
            if (result) this.save(result);
            return result ?? record;
        });
    }

    async recover(hash) {
        if (!hashPattern.test(hash)) throw new Error('Pega el hash completo de la transacción.');
        return this.withLock(async () => {
            const record = this.record();
            if (!['signing', 'pending'].includes(record?.state)) throw new Error('No hay una solicitud pendiente que recuperar.');
            const walletHash = record.state === 'pending' && record.hash.toLowerCase() === hash.toLowerCase()
                ? record.walletHash ?? record.hash : undefined;
            const result = await this.verifyRecord({ ...record, hash }, walletHash);
            if (!result) throw new Error(`Esa transacción todavía no está confirmada. Intenta nuevamente cuando aparezca en ${this.network.label}.`);
            if (result.walletHash && result.walletHash.toLowerCase() !== result.hash.toLowerCase()) delete result.walletHash;
            this.save(result);
            return result;
        });
    }
}
