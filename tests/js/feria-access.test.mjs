import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

function setup(response) {
    let factory;
    const requests = [];
    const redirects = [];
    const password = { value: 'test-password' };
    const context = {
        Alpine: { data: (_, callback) => { factory = callback; }, start() {} },
        window: { location: { assign: url => redirects.push(url) } },
        FormData: class { get() { return 'csrf-test-token'; } },
        fetch: async (url, options) => {
            requests.push({ url, options });
            return response;
        },
    };
    const source = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8')
        .replace("import Alpine from 'alpinejs';", '')
        .replace("import { registerAdministration } from './administration.js';", '')
        .replace('registerAdministration(Alpine);', '')
        .replace("import { registerOperations } from './operations.js';", '')
        .replace('registerOperations(Alpine);', '')
        .replace("import { registerBusiness } from './business.js';", '')
        .replace('registerBusiness(Alpine);', '');
    vm.runInNewContext(source, context);
    const state = factory();
    state.$refs = { form: {
        action: { name: 'action', value: 'login', toString: () => '[object HTMLInputElement]' },
        getAttribute: name => name === 'action' ? '/api/auth' : null,
        querySelector: () => password,
    } };
    return { state, requests, redirects, password };
}

test('login uses the action attribute even with an input named action', async () => {
    const { state, requests, redirects, password } = setup({
        ok: true, json: async () => ({ destination: '/administracion' }),
    });
    await state.submit();
    assert.equal(requests.length, 1);
    assert.equal(requests[0].url, '/api/auth');
    assert.equal(requests[0].options.method, 'POST');
    assert.equal(requests[0].options.headers['X-CSRF-TOKEN'], 'csrf-test-token');
    assert.deepEqual(redirects, ['/administracion']);
    assert.equal(password.value, '');
});

test('failed login displays validation and allows retry without redirecting', async () => {
    const { state, requests, redirects } = setup({
        ok: false, status: 422,
        json: async () => ({ errors: { username: ['Acceso incorrecto.'] } }),
    });
    await state.submit();
    assert.equal(state.error, 'Acceso incorrecto.');
    assert.equal(state.busy, false);
    assert.deepEqual(redirects, []);
    await state.submit();
    assert.equal(requests.length, 2);
});