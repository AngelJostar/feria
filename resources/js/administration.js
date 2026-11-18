async function request(url, payload) {
    const response = await fetch(url, {
        method: payload ? 'POST' : 'GET',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
        credentials: 'same-origin', cache: 'no-store', body: payload ? JSON.stringify(payload) : undefined,
    });
    const value = await response.json().catch(() => ({}));
    if (!response.ok) {
        const error = new Error(Object.values(value.errors || {}).flat()[0] || value.error ||
            (response.status < 500 ? value.message : null) || 'No se pudo completar la solicitud. Reintenta la misma operación.');
        error.status = response.status;
        throw error;
    }
    return value;
}

export function registerAdministration(Alpine) {
    Alpine.data('feriaCatalog', (initial) => ({
        data: initial, view: 'coverage', query: '', environment: 'all', state: 'all', error: '', notice: '',
        busy: false, uncertain: false, pending: null, kind: '', fields: {},
        asset(id) { return this.data.assets.find(a => a.id === id); },
        network(id) { return this.data.networks.find(n => n.id === id); },
        matches(...values) { return values.join(' ').toLowerCase().includes(this.query.trim().toLowerCase()); },
        get pairs() {
            return this.data.pairs.filter(p => this.matches(this.asset(p.asset_id)?.symbol, this.network(p.network_id)?.name, p.identifier) &&
                (this.environment === 'all' || this.network(p.network_id)?.environment === this.environment) &&
                (this.state === 'all' || p.state === this.state));
        },
        get enabled() { return this.data.pairs.filter(p => p.state === 'enabled' && this.integrated(p)).length; },
        integrated(pair) {
            const network = this.network(pair.network_id);
            return ['base-mainnet','base-sepolia','polygon-amoy','arbitrum-sepolia'].includes(network?.id) || ['usdt-ethereum-mainnet','eth-ethereum-mainnet'].includes(pair.id);
        },
        capability(pair, kind) {
            if(!this.integrated(pair)) return false;
            if(kind !== 'send') return true;
            return pair.asset_id === 'usdc' || pair.id === 'usdt-ethereum-mainnet';
        },
        reason(pair) {
            const network=this.network(pair.network_id), asset=this.asset(pair.asset_id);
            if(!this.integrated(pair)) return network?.family === 'bitcoin' ? 'Conexión de Bitcoin pendiente' : 'Pendiente de conector y pruebas en Feria';
            if(!this.capability(pair,'send')) return 'Recepción y consulta; envío de este activo pendiente';
            return network?.environment === 'mainnet' ? (asset?.symbol === 'USDT' ? 'Ethereum Mainnet · hasta 2,000 USDT por envío' : 'Base Mainnet · clientes hasta 2,000 USDC; tesorería hasta 1 USDC por envío') : 'Laboratorio '+network?.name+' · tokens de prueba';
        },
        label(state) { return ({ draft: 'Borrador', testing: 'En pruebas', enabled: 'Habilitado', paused: 'Pausado' })[state] || state; },
        async refresh() {
            if (this.busy) return;
            this.busy = true; this.error = '';
            try { this.data = await request('/api/catalog'); } catch(e) { this.error = e.message; } finally { this.busy = false; }
        },
        open(kind, pair = null) {
            this.kind = kind; this.pending = null; this.uncertain = false; this.error = ''; this.notice = '';
            this.fields = pair ? { id: pair.id, state: pair.state, notes: pair.notes } : {
                id: '', name: '', symbol: '', family: 'evm', environment: 'mainnet', chain_ref: '',
                provider: 'circle', provider_code: '', gas_asset: 'eth', asset_id: 'usdc', network_id: '',
                identifier: '', decimals: 6, state: 'draft', notes: '',
            };
            this.$refs.editor.showModal();
        },
        close() { if (!this.busy && !this.uncertain) this.$refs.editor.close(); },
        async save() {
            if(this.busy) return;
            if(!this.pending) {
                const keys = this.kind === 'asset' ? ['id','name','symbol'] : this.kind === 'network' ?
                    ['id','name','family','environment','chain_ref','provider','provider_code','gas_asset'] :
                    this.kind === 'pair' ? ['asset_id','network_id','identifier','decimals','state','notes'] : ['id','state','notes'];
                this.pending = { action: this.kind === 'edit' ? 'update-pair' : 'create-' + this.kind, key: crypto.randomUUID(),
                    version: this.data.version, data: Object.fromEntries(keys.map(k => [k, k === 'decimals' ? Number(this.fields[k]) : this.fields[k]])) };
            }
            this.busy = true; this.error = '';
            try {
                this.data = await request('/api/catalog', this.pending);
                this.pending = null; this.uncertain = false; this.$refs.editor.close(); this.notice = 'Cambio guardado en el catálogo.';
            } catch(e) {
                this.error = e.message; this.uncertain = !e.status || e.status >= 500;
                if(!this.uncertain) this.pending = null;
            } finally { this.busy = false; }
        },
    }));
    Alpine.data('feriaLab', (initial) => ({
        data: initial, tab: 'operations', kind: 'transfer', source: initial.users[0]?.id || '', target: initial.users[1]?.id || '',
        amount: '100', destination: 'sim:external:prueba-01', name: '', busy: false, error: '', notice: '', intent: null,
        uncertain: false, receipt: null,
        money(value) { return new Intl.NumberFormat('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 6 }).format(value / 1000000); },
        date(value) { return new Date(value).toLocaleString('es-MX', { timeZone: 'America/Mexico_City' }); },
        label(value) { return ({ RESERVED:'Por aprobar', APPROVED:'Aprobado', SUBMITTED:'Enviado · simulado', UNKNOWN:'Por resolver', CONFIRMED:'Confirmado', FAILED:'Fallido', CANCELED:'Cancelado' })[value] || value; },
        get pending() { return this.data.withdrawals.filter(w => !['CONFIRMED','FAILED','CANCELED'].includes(w.state)); },
        user(id) { return this.data.users.find(u => u.id === id); },
        update(snapshot) {
            this.data = snapshot;
            if(!this.user(this.source)) this.source = snapshot.users[0]?.id || '';
            if(!this.user(this.target)) this.target = snapshot.users[1]?.id || '';
        },
        async refresh() {
            if(this.busy) return;
            this.busy = true; this.error = '';
            try { this.update(await request('/api/lab')); } catch(e) { this.error = e.message; } finally { this.busy = false; }
        },
        stage(action, data, title) {
            this.intent = { action, data, key: crypto.randomUUID(), title };
            this.error = ''; this.uncertain = false; this.$refs.confirm.showModal();
        },
        prepare() {
            const data = { userId: this.source, amount: this.amount };
            if(this.kind === 'transfer') data.toUserId = this.target;
            if(this.kind === 'withdraw') data.destination = this.destination;
            if(this.kind === 'deposit') data.reference = 'sim:deposit:' + crypto.randomUUID();
            this.stage(this.kind, data, ({ transfer:'Confirmar transferencia', deposit:'Simular depósito', withdraw:'Reservar retiro', sweep:'Concentrar fondos' })[this.kind]);
        },
        close() { if(!this.busy && !this.uncertain) this.$refs.confirm.close(); },
        async confirm() {
            if(this.busy || !this.intent) return;
            this.busy = true; this.error = '';
            try {
                const { action, data, key } = this.intent;
                const result = await request('/api/lab', { action, data, key });
                this.update(result.snapshot); this.intent = null; this.uncertain = false;
                this.$refs.confirm.close(); this.name = '';
                this.notice = result.replayed ? 'Operación recuperada sin duplicar.' : 'Operación registrada.';
            } catch(e) { this.error = e.message; this.uncertain = !e.status || e.status >= 500; } finally { this.busy = false; }
        },
        showReceipt(event) { this.receipt = event; this.$refs.receipt.showModal(); },
        get receiptLines() { return this.data.journals.filter(j => j.operationId === this.receipt?.id).flatMap(j => j.lines); },
    }));
}
