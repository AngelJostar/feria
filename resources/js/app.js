import { registerBusiness } from './business.js';
import { registerOperations } from './operations.js';
import Alpine from 'alpinejs';
import { registerAdministration } from './administration.js';
import { registerMxDollarAdministration } from './mx-dollar-admin.js';
registerAdministration(Alpine);
registerMxDollarAdministration(Alpine);
registerOperations(Alpine);
registerBusiness(Alpine);

Alpine.data('feriaAccess', (creating = false, walletLink = false) => ({
    creating: creating && !walletLink,
    walletLink,
    show: false,
    busy: false,
    error: '',
    toggle() {
        this.creating = !this.creating;
        this.show = false;
        this.error = '';
        this.$refs.form.reset();
    },
    async submit() {
        if (this.busy) return;
        const fields = new FormData(this.$refs.form);
        this.busy = true;
        this.error = '';
        try {
            const response = await fetch(this.$refs.form.getAttribute('action'), {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': fields.get('_token') },
                body: fields,
                credentials: 'same-origin',
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(Object.values(result.errors || {}).flat()[0] || result.error ||
                    (response.status === 429 ? 'Has realizado varios intentos. Espera antes de volver a entrar.' :
                    response.status === 419 ? 'La sesión venció. Actualiza la página e intenta de nuevo.' :
                    'No pudimos completar el acceso. Intenta de nuevo.'));
            }
            this.$refs.form.querySelector('[name=password]').value = '';
            window.location.assign(result.destination);
        } catch (error) {
            this.error = error.message;
            this.busy = false;
        }
    },
}));
window.Alpine = Alpine;
Alpine.start();
