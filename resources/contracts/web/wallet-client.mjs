import { validateWalletArtifact, validateWalletConfig } from './wallet-network.mjs';
import { formatMxDollarAmount } from './issuance-contract.mjs';

const addressPattern = /^0x[0-9a-f]{40}$/i;
const quantityPattern = /^0x[0-9a-f]{1,64}$/i;
const wordPattern = /^0x[0-9a-f]{64}$/i;
const encodedSymbol = `0x${'20'.padStart(64, '0')}${'3'.padStart(64, '0')}${'4d5824'.padEnd(64, '0')}`;

export class WalletClientError extends Error {
    constructor(code, message) {
        super(message);
        this.name = 'WalletClientError';
        this.code = code;
    }
}

function accountAddress(accounts) {
    if (!Array.isArray(accounts) || !accounts.length || typeof accounts[0] !== 'string'
        || accounts[0].length !== 42 || !addressPattern.test(accounts[0]) || /^0x0{40}$/i.test(accounts[0])) {
        throw new WalletClientError('INVALID_RESPONSE', 'La billetera no devolvió una dirección válida.');
    }
    return accounts[0].toLowerCase();
}

function assertChain(value, config) {
    if (typeof value !== 'string' || value.trim() !== value || !quantityPattern.test(value) || BigInt(value) !== BigInt(config.chainId)) {
        throw new WalletClientError('WRONG_CHAIN', `Selecciona ${config.networkName} en tu billetera.`);
    }
}

function walletError(error, config, method) {
    if (error instanceof WalletClientError) return error;
    if (error?.code === 4001) return new WalletClientError('WALLET_REJECTED', 'Cancelaste la solicitud en tu billetera.');
    if (method === 'wallet_watchAsset' && error?.code === undefined && error?.message === 'Unsupported method: wallet_watchAsset') {
        return new WalletClientError('UNSUPPORTED_METHOD', 'Tu billetera no admite solicitar que se muestre este token desde Feria.');
    }
    if (method === 'wallet_watchAsset' && error?.code === 4100 && typeof error.message === 'string'
        && /\b(?:method(?:\s+wallet_watchAsset)?|wallet_watchAsset)\s+(?:is\s+)?(?:not supported|unsupported)\b|\bunsupported method\b/i.test(error.message)) {
        return new WalletClientError('UNSUPPORTED_METHOD', 'Tu billetera no admite solicitar que se muestre este token desde Feria.');
    }
    if ([4200, -32601].includes(error?.code)) return new WalletClientError('UNSUPPORTED_METHOD', 'Tu billetera no admite esta función.');
    if (error?.code === 4902) return new WalletClientError('WRONG_CHAIN', `Agrega ${config.networkName} en tu billetera para continuar.`);
    if ([4900, 4901].includes(error?.code)) return new WalletClientError('NOT_CONNECTED', `La billetera no está conectada a ${config.networkName}.`);
    return new WalletClientError('WALLET_ERROR', 'No se pudo completar la solicitud en tu billetera.');
}

export class WalletClient {
    constructor({ provider, rpc, artifact, config, onChange = () => {} }) {
        try {
            this.config = validateWalletConfig(config);
            if (!this.config.contractAddress) throw new Error('Missing contract');
        } catch {
            throw new WalletClientError('CONTRACT_UNAVAILABLE', 'MX$ todavía no tiene un contrato válido configurado para esta red.');
        }
        try { this.artifact = validateWalletArtifact(artifact, this.config); }
        catch { throw new WalletClientError('CONTRACT_MISMATCH', 'No se pudo comprobar el contrato MX$ preparado.'); }
        if (!provider || typeof provider.request !== 'function' || typeof rpc !== 'function' || typeof onChange !== 'function') {
            throw new WalletClientError('INVALID_PROVIDER', 'Selecciona una billetera compatible para continuar.');
        }
        this.provider = provider;
        this.rpc = rpc;
        this.onChange = onChange;
        this.account = null;
        this.state = null;
        this.generation = 0;
        this.readVersion = 0;
        this.lifecycle = 0;
        this.connecting = false;
        this.destroyed = false;
        this.onWalletChange = () => this.invalidate();
        for (const event of ['accountsChanged', 'chainChanged', 'disconnect']) {
            this.provider.on?.(event, this.onWalletChange);
        }
    }

    get connected() { return this.account !== null; }

    notify() {
        this.onChange(Object.freeze({ account: this.account, connected: this.connected, state: this.state }));
    }

    invalidate() {
        this.generation++;
        this.readVersion++;
        this.account = null;
        this.state = null;
        this.notify();
    }

    disconnect() {
        this.lifecycle++;
        this.invalidate();
    }

    destroy() {
        this.destroyed = true;
        for (const event of ['accountsChanged', 'chainChanged', 'disconnect']) {
            this.provider.removeListener?.(event, this.onWalletChange);
        }
        this.disconnect();
    }

    assertActive() {
        if (this.destroyed) throw new WalletClientError('NOT_CONNECTED', 'La conexión de esta billetera se cerró.');
    }

    assertCurrent(generation, account, readVersion) {
        this.assertActive();
        if (generation !== this.generation || account !== this.account
            || (readVersion !== undefined && readVersion !== this.readVersion)) {
            throw new WalletClientError('STALE_OPERATION', 'La cuenta o la red cambió. Vuelve a conectar tu billetera.');
        }
    }

    async request(method, params) {
        try { return await this.provider.request({ method, ...(params === undefined ? {} : { params }) }); }
        catch (error) { throw walletError(error, this.config, method); }
    }

    async read(method, params = []) {
        try { return await this.rpc(method, params); }
        catch { throw new WalletClientError('RPC_ERROR', `No se pudo consultar ${this.config.networkName}. Intenta actualizar.`); }
    }

    async verifyAccount(account) {
        const [accounts, chain] = await Promise.all([this.request('eth_accounts'), this.request('eth_chainId')]);
        assertChain(chain, this.config);
        if (!Array.isArray(accounts) || !accounts.length) {
            throw new WalletClientError('NOT_CONNECTED', 'La billetera dejó de compartir la cuenta. Vuelve a conectar.');
        }
        let current;
        try { current = accountAddress(accounts); }
        catch { throw new WalletClientError('ACCOUNT_CHANGED', 'No se pudo comprobar la cuenta. Vuelve a conectar tu billetera.'); }
        if (current !== account) {
            throw new WalletClientError('ACCOUNT_CHANGED', 'La cuenta cambió. Vuelve a conectar tu billetera.');
        }
    }

    async connect() {
        this.assertActive();
        if (this.connecting) throw new WalletClientError('BUSY', 'Ya hay una solicitud de conexión abierta.');
        this.connecting = true;
        this.invalidate();
        const lifecycle = this.lifecycle;
        try {
            const account = accountAddress(await this.request('eth_requestAccounts'));
            this.assertActive();
            if (lifecycle !== this.lifecycle) throw new WalletClientError('STALE_OPERATION', 'La conexión fue cancelada.');
            const generation = this.generation;
            await this.verifyAccount(account);
            if (generation !== this.generation || lifecycle !== this.lifecycle) {
                throw new WalletClientError('STALE_OPERATION', 'La cuenta o la red cambió. Vuelve a conectar tu billetera.');
            }
            this.account = account;
            this.notify();
            return await this.refresh();
        } finally { this.connecting = false; }
    }

    async switchNetwork() {
        this.assertActive();
        this.disconnect();
        await this.request('wallet_switchEthereumChain', [{ chainId: this.config.chainHex }]);
        assertChain(await this.request('eth_chainId'), this.config);
        return this.config.chainId;
    }

    async refresh() {
        this.assertActive();
        if (!this.account) throw new WalletClientError('NOT_CONNECTED', 'Conecta tu billetera para consultar el saldo.');
        const account = this.account;
        const generation = this.generation;
        const readVersion = ++this.readVersion;
        try {
            await this.verifyAccount(account);
            this.assertCurrent(generation, account, readVersion);
            const [chain, block] = await Promise.all([this.read('eth_chainId'), this.read('eth_blockNumber')]);
            assertChain(chain, this.config);
            if (typeof block !== 'string' || block.trim() !== block || !quantityPattern.test(block) || BigInt(block) < BigInt(this.config.deploymentBlock)) {
                throw new WalletClientError('INVALID_RESPONSE', `${this.config.networkName} devolvió un bloque no válido.`);
            }
            const target = this.config.contractAddress;
            const call = data => this.read('eth_call', [{ to: target, data }, block]);
            const [runtime, decimals, symbol, balance] = await Promise.all([
                this.read('eth_getCode', [target, block]), call('0x313ce567'), call('0x95d89b41'),
                call(`0x70a08231${account.slice(2).padStart(64, '0')}`),
            ]);
            this.assertCurrent(generation, account, readVersion);
            if (typeof runtime !== 'string' || runtime.toLowerCase() !== this.artifact.deployedBytecode.toLowerCase()
                || typeof decimals !== 'string' || decimals.length !== 66 || !wordPattern.test(decimals) || BigInt(decimals) !== 6n
                || typeof symbol !== 'string' || symbol.toLowerCase() !== encodedSymbol) {
                throw new WalletClientError('CONTRACT_MISMATCH', 'El contrato consultado no corresponde a MX$ en esta red.');
            }
            if (typeof balance !== 'string' || balance.length !== 66 || !wordPattern.test(balance)) {
                throw new WalletClientError('INVALID_RESPONSE', `${this.config.networkName} devolvió un saldo no válido.`);
            }
            await this.verifyAccount(account);
            this.assertCurrent(generation, account, readVersion);
            this.state = Object.freeze({ account, contractAddress: target, chainId: this.config.chainId, blockNumber: block,
                balance: formatMxDollarAmount(balance), balanceUnits: BigInt(balance).toString(), symbol: 'MX$', decimals: 6 });
            this.notify();
            return this.state;
        } catch (error) {
            if (generation === this.generation && readVersion === this.readVersion) {
                if (['ACCOUNT_CHANGED', 'WRONG_CHAIN', 'NOT_CONNECTED'].includes(error?.code)) this.invalidate();
                else { this.state = null; this.notify(); }
            }
            throw error;
        }
    }

    async watchAsset() {
        const state = await this.refresh();
        const generation = this.generation;
        const asset = Object.freeze({ address: state.contractAddress, chainId: this.config.chainId, symbol: 'MX$', decimals: 6 });
        try {
            await this.verifyAccount(state.account);
            this.assertCurrent(generation, state.account);
            const requested = await this.request('wallet_watchAsset', {
                type: 'ERC20', options: { address: asset.address, symbol: asset.symbol, decimals: asset.decimals },
            });
            this.assertCurrent(generation, state.account);
            if (typeof requested !== 'boolean') throw new WalletClientError('INVALID_RESPONSE', 'La billetera no confirmó la solicitud de importación.');
            return { supported: true, requested, asset };
        } catch (error) {
            this.assertCurrent(generation, state.account);
            if (['ACCOUNT_CHANGED', 'WRONG_CHAIN', 'NOT_CONNECTED'].includes(error?.code)) this.invalidate();
            if (error?.code === 'UNSUPPORTED_METHOD') return { supported: false, requested: false, asset };
            throw error;
        }
    }
}
