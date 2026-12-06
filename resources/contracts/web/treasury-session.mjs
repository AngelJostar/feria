import { ADMIN_ADDRESS } from './deployment.mjs';
import { IssuanceSession, unsignedTransferArchiveKey } from './issuance-session.mjs';
import { prepareTreasuryOperation } from './treasury-contract.mjs';

export { issuanceStorageKey as treasuryStorageKey } from './issuance-session.mjs';

export class TreasurySession extends IssuanceSession {
    async withdrawUnsignedTransfer({ recordId, confirmedUnsigned } = {}) {
        this.prepared = null;
        if (confirmedUnsigned !== true || typeof recordId !== 'string' || !recordId) {
            throw new Error('Confirma expresamente que nunca firmaste este envío antes de retirar su solicitud.');
        }
        const version = this.revision;
        return this.withLock(async () => {
            const record = this.record();
            if (record?.id !== recordId || record.kind !== 'transfer' || record.state !== 'signing'
                || Object.hasOwn(record, 'hash') || Object.hasOwn(record, 'walletHash') || Object.hasOwn(record, 'withdrawal')) {
                throw new Error('Solo se puede retirar el envío sin firma seleccionado, sin hash ni confirmación conocida.');
            }
            const original = this.storage.getItem(this.storageKey);
            const assertUnchanged = () => {
                if (version !== this.revision || this.storage.getItem(this.storageKey) !== original) {
                    throw new Error('La conexión o la solicitud cambió durante la comprobación. Revisa nuevamente el envío.');
                }
            };
            await this.currentTransaction(record);
            await this.assertRpcChain();
            const block = await this.rpc('eth_getBlockByNumber', ['latest', false]);
            if (typeof block?.number !== 'string' || !/^0x[0-9a-f]+$/i.test(block.number) || BigInt(block.number) === 0n
                || typeof block.hash !== 'string' || !/^0x[0-9a-f]{64}$/i.test(block.hash) || /^0x0{64}$/i.test(block.hash)) {
                throw new Error('No se pudo fijar un bloque válido para comprobar la solicitud.');
            }
            const state = await this.readState(block.number);
            this.assertOperation(record, state);
            const balanceData = `0x70a08231${record.recipient.slice(2).toLowerCase().padStart(64, '0')}`;
            const recipientBalance = await this.rpc('eth_call', [{ to: this.contractAddress, data: balanceData }, block.number]);
            if (typeof recipientBalance !== 'string' || !/^0x[0-9a-f]{64}$/i.test(recipientBalance)
                || state.balance + BigInt(recipientBalance) > state.supply) {
                throw new Error('Los saldos del envío no son coherentes con el suministro de MX$.');
            }
            const nonces = {};
            for (const [label, tag] of [['block', block.number], ['latest', 'latest'], ['pending', 'pending']]) {
                const nonce = await this.rpc('eth_getTransactionCount', [ADMIN_ADDRESS, tag]);
                if (typeof nonce !== 'string' || !/^0x[0-9a-f]+$/i.test(nonce) || BigInt(nonce) !== BigInt(record.nonce)) {
                    throw new Error('La cuenta tiene otra actividad o una operación pendiente. Recupera su transacción antes de continuar.');
                }
                nonces[label] = nonce;
            }
            const walletNonces = {};
            for (const tag of ['latest', 'pending']) {
                const nonce = await this.wallet().request({ method: 'eth_getTransactionCount', params: [ADMIN_ADDRESS, tag] });
                const valid = (typeof nonce === 'string' && /^0x[0-9a-f]+$/i.test(nonce))
                    || (typeof nonce === 'number' && Number.isSafeInteger(nonce) && nonce >= 0);
                if (!valid || BigInt(nonce) !== BigInt(record.nonce)) {
                    throw new Error('MetaMask muestra otra actividad o una operación pendiente. Conservamos la solicitud.');
                }
                walletNonces[tag] = `0x${BigInt(nonce).toString(16)}`;
            }
            const canonical = await this.rpc('eth_getBlockByNumber', [block.number, false]);
            if (canonical?.number !== block.number || typeof canonical.hash !== 'string' || canonical.hash.toLowerCase() !== block.hash.toLowerCase()) {
                throw new Error('El bloque de comprobación cambió. Conservamos la solicitud para revisarla nuevamente.');
            }
            await this.currentTransaction(record);
            await this.assertRpcChain();
            assertUnchanged();

            const archiveKey = unsignedTransferArchiveKey(this.storageKey, record.id);
            let withdrawal = {
                reason: 'user-declared-unsigned', confirmedUnsigned: true, withdrawnAt: new Date().toISOString(), archiveKey,
                evidence: {
                    chainId: this.chainId, contractAddress: this.contractAddress, account: ADMIN_ADDRESS,
                    blockNumber: block.number, blockHash: block.hash, runtimeMatches: true, decimals: state.decimals.toString(),
                    supply: state.supply.toString(), treasuryBalance: state.balance.toString(), recipientBalance: BigInt(recipientBalance).toString(),
                    paused: state.paused.toString(), nonces, walletNonces,
                },
            };
            const existing = this.storage.getItem(archiveKey);
            let archive;
            if (existing !== null) {
                const saved = JSON.parse(existing);
                if (JSON.stringify(saved?.record) !== JSON.stringify(record)
                    || saved.withdrawal?.reason !== 'user-declared-unsigned' || saved.withdrawal.confirmedUnsigned !== true
                    || saved.withdrawal.archiveKey !== archiveKey || typeof saved.withdrawal.withdrawnAt !== 'string'
                    || !Number.isFinite(Date.parse(saved.withdrawal.withdrawnAt))) {
                    throw new Error('El historial conservado no corresponde a esta solicitud. No se retiró el envío.');
                }
                withdrawal = saved.withdrawal;
                archive = existing;
            } else {
                archive = JSON.stringify({ record, withdrawal });
                this.storage.setItem(archiveKey, archive);
            }
            if (this.storage.getItem(archiveKey) !== archive) {
                throw new Error('No se pudo conservar el historial de la solicitud. El envío sigue bloqueado.');
            }
            assertUnchanged();
            const withdrawn = { ...record, state: 'withdrawn', withdrawal };
            this.save(withdrawn);
            const saved = this.record();
            if (JSON.stringify(saved) !== JSON.stringify(withdrawn)) {
                throw new Error('No se pudo guardar la retirada. El historial original permanece conservado.');
            }
            this.invalidate();
            return saved;
        });
    }

    readKinds() {
        return [...super.readKinds(), 'pauser'];
    }

    prepareOperation(kind, rawAmount, recipient) {
        return prepareTreasuryOperation(kind, rawAmount, recipient, this.contractAddress, this.chainId);
    }

    assertOperation(operation, state) {
        super.assertOperation(operation, state);
        if (['transfer', 'burn'].includes(operation.kind)) {
            if (state.paused !== 0n) throw new Error('El contrato está pausado.');
            if (BigInt(operation.amount) > state.balance) throw new Error('La cantidad supera el saldo disponible de tesorería.');
        }
        if (operation.kind === 'grant-pauser' && state.pauser === 1n) {
            throw new Error('El permiso de pausa ya está habilitado.');
        }
        if (['pause', 'unpause'].includes(operation.kind)) {
            if (state.pauser !== 1n) throw new Error('Primero habilita el permiso de pausa.');
            if (operation.kind === 'pause' && state.paused !== 0n) throw new Error('El contrato ya está pausado.');
            if (operation.kind === 'unpause' && state.paused !== 1n) throw new Error('El contrato ya está activo.');
        }
    }
}
