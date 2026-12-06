import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { request } from 'node:http';
import { after, before, test } from 'node:test';

import { createDeploymentServer, walletContentSecurityPolicy } from '../scripts/serve-deployment.mjs';
import { CONTRACT_ADDRESS } from './mx-dollar-fixture.mjs';

let server;
let port;

before(async () => {
    server = createDeploymentServer({ chainId: 84532, contractAddress: null, deploymentBlock: null });
    await new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(0, '127.0.0.1', resolve);
    });
    port = server.address().port;
});

after(async () => {
    if (server?.listening) {
        await new Promise((resolve, reject) => server.close(error => error ? reject(error) : resolve()));
    }
});

function send(path, { method = 'GET', headers = {}, serverPort = port } = {}) {
    return new Promise((resolve, reject) => {
        const req = request({ hostname: '127.0.0.1', port: serverPort, path, method, headers }, res => {
            const chunks = [];
            res.on('data', chunk => chunks.push(chunk));
            res.on('end', () => resolve({ status: res.statusCode, headers: res.headers, body: Buffer.concat(chunks) }));
            res.on('error', reject);
        });
        req.on('error', reject);
        req.end();
    });
}

test('serves only the known page and assets with their expected bytes and types', async () => {
    const resources = [
        ['/', 'index.html', 'text/html'],
        ['/app.css', 'app.css', 'text/css'],
        ['/app.mjs', 'app.mjs', 'text/javascript'],
        ['/deployment.mjs', 'deployment.mjs', 'text/javascript'],
        ['/deployment-config.mjs', 'deployment-config.mjs', 'text/javascript'],
        ['/issuance.html', 'issuance.html', 'text/html'],
        ['/issuance.mjs', 'issuance.mjs', 'text/javascript'],
        ['/issuance-contract.mjs', 'issuance-contract.mjs', 'text/javascript'],
        ['/issuance-session.mjs', 'issuance-session.mjs', 'text/javascript'],
        ['/wallet.html', 'wallet.html', 'text/html'],
        ['/wallet.css', 'wallet.css', 'text/css'],
        ['/wallet.mjs', 'wallet.mjs', 'text/javascript'],
        ['/wallet-client.mjs', 'wallet-client.mjs', 'text/javascript'],
        ['/wallet-network.mjs', 'wallet-network.mjs', 'text/javascript'],
        ['/sponsored-receipt.mjs', 'sponsored-receipt.mjs', 'text/javascript'],
    ];
    for (const [path, file, type] of resources) {
        const result = await send(path);
        assert.equal(result.status, 200, path);
        assert.ok(result.headers['content-type'].startsWith(type), path);
        assert.deepEqual(result.body, readFileSync(new URL(`../web/${file}`, import.meta.url)), path);
        assert.equal(result.headers['cache-control'], 'no-store');
        assert.equal(result.headers['x-content-type-options'], 'nosniff');
        assert.equal(result.headers['x-frame-options'], 'DENY');
        assert.equal(result.headers['referrer-policy'], 'no-referrer');
        assert.match(result.headers['content-security-policy'], /frame-ancestors 'none'/);
        assert.match(result.headers['content-security-policy'], /connect-src 'self' https:\/\/sepolia\.base\.org/);
        assert.equal(result.headers['access-control-allow-origin'], undefined);
    }
});

test('serves the validated MX$ artifact without changing its bytecode or ABI', async () => {
    const result = await send('/artifact.json');
    assert.equal(result.status, 200);
    const actual = JSON.parse(result.body);
    const expected = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json', import.meta.url)));
    assert.equal(actual.contractName, 'MXDollarTestnet');
    assert.deepEqual(actual, expected);
});

test('Mainnet preparation assets use their own RPC policy while Sepolia remains unchanged', async () => {
    const resources = [
        ['mainnet.html', 'text/html'], ['mainnet.css', 'text/css'], ['mainnet-ui.mjs', 'text/javascript'],
        ['mainnet-deployment.mjs', 'text/javascript'], ['mainnet-issuance-contract.mjs', 'text/javascript'],
        ['mainnet-sponsored-receipt.mjs', 'text/javascript'], ['mainnet-pilot-session.mjs', 'text/javascript'],
    ];
    const sepoliaPolicy = (await send('/')).headers['content-security-policy'];
    for (const [file, type] of resources) {
        const result = await send(`/${file}`);
        assert.equal(result.status, 200, file);
        assert.ok(result.headers['content-type'].startsWith(type), file);
        assert.deepEqual(result.body, readFileSync(new URL(`../web/${file}`, import.meta.url)), file);
        assert.equal(result.headers['content-security-policy'], sepoliaPolicy.replace('https://sepolia.base.org', 'https://mainnet.base.org https://base-rpc.publicnode.com'));
        assert.doesNotMatch(result.headers['content-security-policy'], /sepolia|unsafe-inline|unsafe-eval/);
        assert.equal(result.headers['cache-control'], 'no-store');
        assert.equal(result.headers['access-control-allow-origin'], undefined);
    }
    assert.equal((await send('/issuance.html')).headers['content-security-policy'], sepoliaPolicy);
    assert.doesNotMatch(sepoliaPolicy, /mainnet\.base\.org|publicnode\.com/);
    assert.doesNotMatch((await send('/wallet.html')).headers['content-security-policy'], /mainnet\.base\.org|publicnode\.com/);
});

test('Mainnet candidate artifact is isolated from the unchanged testnet contract', async () => {
    const result = await send('/mainnet-artifact.json');
    assert.equal(result.status, 200);
    const actual = JSON.parse(result.body);
    const expected = JSON.parse(readFileSync(new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url)));
    assert.equal(actual.contractName, 'MXDollar');
    assert.deepEqual(actual, expected);
    assert.deepEqual(actual.abi.filter(entry => entry.type === 'constructor')[0].inputs,
        [{ internalType: 'address', name: 'initialAdmin', type: 'address' }]);
    assert.equal(actual.abi.some(entry => entry.type === 'function' && entry.name === 'cap'), false);
    assert.equal(JSON.parse((await send('/artifact.json')).body).contractName, 'MXDollarTestnet');
});

test('missing or incorrect Mainnet artifacts fail closed without breaking Sepolia routes', async t => {
    for (const source of [new URL('../artifacts/unavailable.json', import.meta.url),
        new URL('../artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json', import.meta.url)]) {
        const isolated = createDeploymentServer({ chainId: 84532, contractAddress: null, deploymentBlock: null }, { mainnetArtifactSource: source });
        await new Promise((resolve, reject) => {
            isolated.once('error', reject);
            isolated.listen(0, '127.0.0.1', resolve);
        });
        t.after(() => new Promise((resolve, reject) => isolated.close(error => error ? reject(error) : resolve())));
        const options = { serverPort: isolated.address().port };
        assert.equal((await send('/mainnet-artifact.json', options)).status, 503);
        assert.equal((await send('/artifact.json', options)).status, 200);
        assert.equal((await send('/deployment-config.json', options)).status, 200);
    }
});

test('Coinbase SDK is local and exposes only its browser bundle when installed', async () => {
    const bundle = new URL('../node_modules/@base-org/account/dist/base-account.min.js', import.meta.url);
    const result = await send('/coinbase-sdk.js');
    if (existsSync(bundle)) {
        assert.equal(result.status, 200);
        assert.match(result.headers['content-type'], /^text\/javascript/);
        assert.deepEqual(result.body, readFileSync(bundle));
    } else {
        assert.equal(result.status, 503);
        assert.equal(result.body.toString(), 'La conexión con Coinbase Wallet todavía no está disponible.');
    }
    assert.equal((await send('/node_modules/@base-org/account/package.json')).status, 404);
});

test('only the wallet page permits the two reviewed SDK styles and its embedded font', async () => {
    const strictPolicy = (await send('/')).headers['content-security-policy'];
    assert.equal((await send('/issuance.html')).headers['content-security-policy'], strictPolicy);
    assert.equal((await send('/wallet.mjs')).headers['content-security-policy'], strictPolicy);
    assert.doesNotMatch(strictPolicy, /sha256-|font-src|unsafe-inline|unsafe-eval/);

    const walletPolicy = (await send('/wallet.html')).headers['content-security-policy'];
    if (!existsSync(new URL('../node_modules/@base-org/account/dist/base-account.min.js', import.meta.url))) {
        assert.equal(walletPolicy, strictPolicy);
        return;
    }
    const stylePolicy = "style-src 'self' 'sha256-AnYKu8C/vACW5JPyxc9C9CqxUGObSSym1Rr2+XWG2FY=' 'sha256-V5jbPU7pNQazG6hMJKOsXb9rC5Tj0GlLGy1+yKHBeUk='; font-src 'self' data:;";
    assert.equal(walletPolicy, strictPolicy.replace("style-src 'self';", stylePolicy));
    assert.doesNotMatch(walletPolicy, /unsafe-inline|unsafe-eval|https:\/\/[^; ]*coinbase/);
    assert.equal((await send('/wallet.html', { method: 'HEAD' })).headers['content-security-policy'], walletPolicy);
});

test('missing SDK files keep the wallet policy strict without executing vendor code', async () => {
    const strictPolicy = (await send('/')).headers['content-security-policy'];
    assert.equal(walletContentSecurityPolicy(new URL('../test/sdk-not-installed/', import.meta.url)), strictPolicy);
    assert.equal(walletContentSecurityPolicy(new URL('../web/', import.meta.url)), strictPolicy);
});

test('HEAD has the same metadata as GET and does not send the response body', async () => {
    for (const path of ['/', '/wallet.html', '/artifact.json', '/deployment-config.json', '/mainnet.html', '/mainnet-artifact.json', '/mainnet-config.json', '/wallet-config.json', '/wallet-artifact.json']) {
        const get = await send(path);
        const head = await send(path, { method: 'HEAD' });
        assert.equal(head.status, 200);
        assert.equal(head.body.length, 0);
        assert.equal(head.headers['content-length'], String(get.body.length));
        assert.equal(head.headers['content-type'], get.headers['content-type']);
    }
});

test('never exposes arbitrary files, traversal, package metadata or private configuration', async () => {
    for (const path of ['/.env', '/package.json', '/node_modules/hardhat/package.json', '/../package.json', '/%2e%2e/.env', '/web/index.html', '/artifact.json/extra', '/app.mjs?file=.env', 'http://evil.example/artifact.json',
        '/mainnet-config.json?chainId=1', '/mainnet-artifact.json/extra', '/artifacts/src/MXDollar.sol/MXDollar.json', '/mainnet-ui.mjs?file=.env']) {
        const result = await send(path);
        assert.equal(result.status, 404, path);
        assert.equal(result.body.toString(), 'Recurso no disponible.');
    }
});

test('rejects mutation and preflight methods', async () => {
    for (const method of ['POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'TRACE']) {
        for (const path of ['/artifact.json', '/mainnet-artifact.json', '/mainnet-config.json', '/wallet-config.json', '/wallet-artifact.json']) {
            const result = await send(path, { method });
            assert.equal(result.status, 405, `${method} ${path}`);
            assert.equal(result.headers.allow, 'GET, HEAD');
        }
    }
});

test('rejects DNS rebinding hosts and accepts only the exact loopback host and port', async () => {
    for (const host of ['evil.example', `localhost:${port}`, `127.0.0.1:${port + 1}`, '127.0.0.1', `127.0.0.1:${port}.evil.example`]) {
        for (const path of ['/artifact.json', '/mainnet-config.json', '/mainnet-artifact.json', '/wallet-config.json', '/wallet-artifact.json']) {
            assert.equal((await send(path, { headers: { Host: host } })).status, 403, `${host} ${path}`);
        }
    }
    assert.equal((await send('/artifact.json', { headers: { Host: `127.0.0.1:${port}` } })).status, 200);
});

test('rejects foreign or opaque origins and cross-site browser requests', async () => {
    for (const origin of ['https://evil.example', 'null', `http://localhost:${port}`, `https://127.0.0.1:${port}`]) {
        for (const path of ['/artifact.json', '/mainnet-config.json', '/mainnet-artifact.json', '/wallet-config.json', '/wallet-artifact.json']) {
            assert.equal((await send(path, { headers: { Origin: origin } })).status, 403, `${origin} ${path}`);
        }
    }
    assert.equal((await send('/artifact.json', { headers: { Origin: `http://127.0.0.1:${port}` } })).status, 200);
    assert.equal((await send('/artifact.json', { headers: { 'Sec-Fetch-Site': 'cross-site' } })).status, 403);
    assert.equal((await send('/mainnet.html', { headers: { 'Sec-Fetch-Site': 'cross-site' } })).status, 403);
});

test('Mainnet wallet routes expose only the active contract while Sepolia console stays isolated', async t => {
    const active = { chainId: 8453, contractAddress: '0x467f85f4210b285f27a00f82a6d7d4f88770656d', deploymentBlock: 65999109 };
    const testnet = { chainId: 84532, contractAddress: CONTRACT_ADDRESS, deploymentBlock: 66481860 };
    const configured = createDeploymentServer({ ...active, privateValue: 'private-secret' }, { testnetConfig: testnet });
    await new Promise((resolve, reject) => { configured.once('error', reject); configured.listen(0, '127.0.0.1', resolve); });
    t.after(() => new Promise((resolve, reject) => configured.close(error => error ? reject(error) : resolve())));
    const options = { serverPort: configured.address().port };
    const actual = await send('/wallet-config.json', options);
    assert.equal(actual.status, 200);
    assert.deepEqual(JSON.parse(actual.body), active);
    assert.equal(actual.body.toString().includes('private-secret'), false);
    assert.deepEqual(JSON.parse((await send('/deployment-config.json', options)).body), testnet);
    assert.equal(JSON.parse((await send('/wallet-artifact.json', options)).body).contractName, 'MXDollar');
    assert.equal(JSON.parse((await send('/artifact.json', options)).body).contractName, 'MXDollarTestnet');
    const policy = (await send('/wallet.html', options)).headers['content-security-policy'];
    assert.match(policy, /connect-src 'self' https:\/\/mainnet\.base\.org;/);
    assert.doesNotMatch(policy, /sepolia|publicnode|unsafe-inline|unsafe-eval/);
    assert.match((await send('/issuance.html', options)).headers['content-security-policy'], /sepolia\.base\.org/);
    assert.equal((await send('/wallet-artifact.json', { ...options, headers: { 'Sec-Fetch-Site': 'cross-site' } })).status, 403);
});

test('an unavailable Mainnet artifact cannot fall back to the Sepolia token in the active wallet', async t => {
    const configured = createDeploymentServer({ chainId: 8453,
        contractAddress: '0x467f85f4210b285f27a00f82a6d7d4f88770656d', deploymentBlock: 65999109 }, {
        mainnetArtifactSource: new URL('../artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json', import.meta.url),
        testnetConfig: { chainId: 84532, contractAddress: null, deploymentBlock: null },
    });
    await new Promise((resolve, reject) => { configured.once('error', reject); configured.listen(0, '127.0.0.1', resolve); });
    t.after(() => new Promise((resolve, reject) => configured.close(error => error ? reject(error) : resolve())));
    const options = { serverPort: configured.address().port };
    assert.equal((await send('/wallet-artifact.json', options)).status, 503);
    assert.equal((await send('/artifact.json', options)).status, 200);
    assert.equal(JSON.parse((await send('/wallet-config.json', options)).body).chainId, 8453);
});

test('Sepolia configuration remains unset independently of the confirmed Mainnet deployment', async () => {
    const result = await send('/deployment-config.json');
    assert.equal(result.status, 200);
    assert.deepEqual(JSON.parse(result.body), { chainId: 84532, contractAddress: null, deploymentBlock: null });

    const mainnet = await send('/mainnet-config.json');
    assert.equal(mainnet.status, 200);
    const pilot = JSON.parse(mainnet.body);
    assert.equal(pilot.chainId, 8453);
    assert.equal(pilot.contractAddress, '0x467f85f4210b285f27a00f82a6d7d4f88770656d');
    assert.equal(pilot.deploymentBlock, 65999109);
});

test('a configured server exposes only the public deployment fields', async t => {
    const configured = createDeploymentServer({ chainId: 84532, contractAddress: CONTRACT_ADDRESS,
        deploymentBlock: 16, unrelatedPrivateValue: 'must-never-be-published' });
    await new Promise((resolve, reject) => {
        configured.once('error', reject);
        configured.listen(0, '127.0.0.1', resolve);
    });
    t.after(() => new Promise((resolve, reject) => configured.close(error => error ? reject(error) : resolve())));
    const result = await send('/deployment-config.json', { serverPort: configured.address().port });
    assert.equal(result.status, 200);
    assert.deepEqual(JSON.parse(result.body), { chainId: 84532, contractAddress: CONTRACT_ADDRESS, deploymentBlock: 16 });
    const mainnet = await send('/mainnet-config.json', { serverPort: configured.address().port });
    assert.equal(mainnet.status, 200);
    const pilot = JSON.parse(mainnet.body);
    assert.equal(pilot.chainId, 8453);
    assert.equal(pilot.network, 'base-mainnet');
    assert.equal(pilot.rpcUrl, 'https://mainnet.base.org');
    assert.equal(pilot.contractAddress, '0x467f85f4210b285f27a00f82a6d7d4f88770656d');
    assert.equal(pilot.deploymentBlock, 65999109);
    assert.equal(pilot.adminAddress.toLowerCase(), '0x51b2f492dd67862b6a206e71c0b787feea4cb933');
    assert.equal(pilot.treasuryAddress.toLowerCase(), pilot.adminAddress.toLowerCase());
    assert.equal(pilot.initialMint, '1000');
    assert.equal(pilot.initialMintUnits, '1000000000');
    assert.equal(pilot.decimals, 6);
    assert.deepEqual(Object.keys(pilot).sort(), ['adminAddress', 'chainId', 'contractAddress', 'decimals', 'deploymentBlock',
        'initialMint', 'initialMintUnits', 'network', 'rpcUrl', 'treasuryAddress'].sort());
    assert.equal(mainnet.body.toString().includes(CONTRACT_ADDRESS), false);
    assert.equal(mainnet.body.toString().includes('must-never-be-published'), false);
});
