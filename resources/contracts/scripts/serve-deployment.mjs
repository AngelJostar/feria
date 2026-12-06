import { createHash } from 'node:crypto';
import { readFile, readFileSync, statSync } from 'node:fs';
import { createServer } from 'node:http';
import { pathToFileURL } from 'node:url';

import { validateArtifact } from '../web/deployment.mjs';
import { validateDeploymentConfig } from '../web/deployment-config.mjs';
import { validateMainnetArtifact, validateMainnetConfig } from '../web/mainnet-deployment.mjs';
import { validateWalletConfig } from '../web/wallet-network.mjs';

const artifactUrl = new URL('../artifacts/src/MXDollarTestnet.sol/MXDollarTestnet.json', import.meta.url);
const mainnetArtifactUrl = new URL('../artifacts/src/MXDollar.sol/MXDollar.json', import.meta.url);
const mainnetConfig = Object.freeze({
    chainId: 8453, network: 'base-mainnet', rpcUrl: 'https://mainnet.base.org',
    contractAddress: '0x467F85F4210B285F27A00F82A6d7d4f88770656D', deploymentBlock: 65999109,
    adminAddress: '0x51b2F492dd67862b6A206e71c0B787FeeA4cb933',
    treasuryAddress: '0x51b2F492dd67862b6A206e71c0B787FeeA4cb933',
    decimals: 6, initialMint: '1000', initialMintUnits: '1000000000',
});
const coinbaseSdkUrl = new URL('../node_modules/@base-org/account/', import.meta.url);
const publicFiles = new Map([
    ['/', ['index.html', 'text/html; charset=utf-8']],
    ['/app.css', ['app.css', 'text/css; charset=utf-8']],
    ['/app.mjs', ['app.mjs', 'text/javascript; charset=utf-8']],
    ['/deployment.mjs', ['deployment.mjs', 'text/javascript; charset=utf-8']],
    ['/deployment-config.mjs', ['deployment-config.mjs', 'text/javascript; charset=utf-8']],
    ['/issuance.html', ['issuance.html', 'text/html; charset=utf-8']],
    ['/issuance.mjs', ['issuance.mjs', 'text/javascript; charset=utf-8']],
    ['/issuance-contract.mjs', ['issuance-contract.mjs', 'text/javascript; charset=utf-8']],
    ['/issuance-session.mjs', ['issuance-session.mjs', 'text/javascript; charset=utf-8']],
    ['/wallet.html', ['wallet.html', 'text/html; charset=utf-8']],
    ['/wallet.css', ['wallet.css', 'text/css; charset=utf-8']],
    ['/wallet.mjs', ['wallet.mjs', 'text/javascript; charset=utf-8']],
    ['/wallet-client.mjs', ['wallet-client.mjs', 'text/javascript; charset=utf-8']],
    ['/wallet-network.mjs', ['wallet-network.mjs', 'text/javascript; charset=utf-8']],
    ['/sponsored-receipt.mjs', ['sponsored-receipt.mjs', 'text/javascript; charset=utf-8']],
    ['/mainnet.html', ['mainnet.html', 'text/html; charset=utf-8']],
    ['/mainnet-ui.mjs', ['mainnet-ui.mjs', 'text/javascript; charset=utf-8']],
    ['/mainnet.css', ['mainnet.css', 'text/css; charset=utf-8']],
    ['/mainnet-deployment.mjs', ['mainnet-deployment.mjs', 'text/javascript; charset=utf-8']],
    ['/mainnet-issuance-contract.mjs', ['mainnet-issuance-contract.mjs', 'text/javascript; charset=utf-8']],
    ['/mainnet-sponsored-receipt.mjs', ['mainnet-sponsored-receipt.mjs', 'text/javascript; charset=utf-8']],
    ['/mainnet-pilot-session.mjs', ['mainnet-pilot-session.mjs', 'text/javascript; charset=utf-8']],
]);
const mainnetPaths = new Set([...publicFiles.keys()].filter(path => path.startsWith('/mainnet'))
    .concat(['/mainnet-artifact.json', '/mainnet-config.json']));
const securityHeaders = {
    'Cache-Control': 'no-store',
    'Content-Security-Policy': "default-src 'self'; script-src 'self'; style-src 'self'; connect-src 'self' https://sepolia.base.org; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
    'Cross-Origin-Resource-Policy': 'same-origin',
    'Referrer-Policy': 'no-referrer',
    'X-Content-Type-Options': 'nosniff',
    'X-Frame-Options': 'DENY',
};

export function walletContentSecurityPolicy(sdkUrl = coinbaseSdkUrl) {
    const strictPolicy = securityHeaders['Content-Security-Policy'];
    try {
        const metadata = JSON.parse(readFileSync(new URL('package.json', sdkUrl), 'utf8'));
        if (metadata.name !== '@base-org/account' || metadata.version !== '2.6.0'
            || metadata.browser !== 'dist/base-account.min.js'
            || !statSync(new URL(metadata.browser, sdkUrl)).isFile()) return strictPolicy;

        const styles = [
            ['dist/ui/Dialog/Dialog-css.js', /^export default \(\(\) => `([^`]+)`\)\(\);\s*(?:\/\/# sourceMappingURL=Dialog-css\.js\.map\s*)?$/],
            ['dist/ui/assets/fontFaceCSS.js', /^export const FONT_FACE_CSS = `([^`]+)`;\s*(?:\/\/# sourceMappingURL=fontFaceCSS\.js\.map\s*)?$/],
        ].map(([path, pattern]) => {
            const source = readFileSync(new URL(path, sdkUrl), 'utf8');
            const literal = source.match(pattern)?.[1];
            if (!literal || literal.length > 100_000 || /\\|\$\{/.test(literal)) {
                throw new Error('Unsupported SDK stylesheet.');
            }
            return literal.replace(/\r\n?/g, '\n');
        });
        const hashes = styles.map(style => `'sha256-${createHash('sha256').update(style).digest('base64')}'`);
        return strictPolicy.replace("style-src 'self';", `style-src 'self' ${hashes.join(' ')}; font-src 'self' data:;`);
    } catch {
        return strictPolicy;
    }
}

export function createDeploymentServer(config = {
    chainId: Number(process.env.MX_DOLLAR_CHAIN_ID || 84532),
    contractAddress: process.env.MX_DOLLAR_CONTRACT_ADDRESS || null,
    deploymentBlock: process.env.MX_DOLLAR_DEPLOYMENT_BLOCK ? Number(process.env.MX_DOLLAR_DEPLOYMENT_BLOCK) : null,
}, { mainnetArtifactSource = mainnetArtifactUrl, testnetConfig = {
    chainId: 84532,
    contractAddress: process.env.MX_DOLLAR_TESTNET_CONTRACT_ADDRESS || null,
    deploymentBlock: process.env.MX_DOLLAR_TESTNET_DEPLOYMENT_BLOCK ? Number(process.env.MX_DOLLAR_TESTNET_DEPLOYMENT_BLOCK) : null,
} } = {}) {
    const walletConfig = validateWalletConfig(config);
    const artifact = validateArtifact(JSON.parse(readFileSync(artifactUrl, 'utf8')));
    const artifactBody = Buffer.from(JSON.stringify(artifact));
    const configBody = Buffer.from(JSON.stringify(validateDeploymentConfig(walletConfig.testnet ? config : testnetConfig)));
    const walletConfigBody = Buffer.from(JSON.stringify({ chainId: walletConfig.chainId,
        contractAddress: walletConfig.contractAddress, deploymentBlock: walletConfig.deploymentBlock }));
    const mainnetConfigBody = Buffer.from(JSON.stringify(validateMainnetConfig(mainnetConfig)));
    let mainnetArtifactBody = null;
    try {
        mainnetArtifactBody = Buffer.from(JSON.stringify(validateMainnetArtifact(JSON.parse(readFileSync(mainnetArtifactSource, 'utf8')))));
    } catch {
        // An unavailable Mainnet candidate must not disable the existing testnet console.
    }
    const mainnetPolicy = securityHeaders['Content-Security-Policy'].replace('https://sepolia.base.org', 'https://mainnet.base.org https://base-rpc.publicnode.com');
    const walletArtifactBody = walletConfig.testnet ? artifactBody : mainnetArtifactBody;
    const walletPolicy = walletContentSecurityPolicy().replace('https://sepolia.base.org', walletConfig.rpcUrl);
    const server = createServer((request, response) => {
        const finish = (status, body, contentType = 'text/plain; charset=utf-8', extraHeaders = {}) => {
            const bytes = Buffer.isBuffer(body) ? body : Buffer.from(body);
            response.writeHead(status, {
                ...securityHeaders,
                ...(mainnetPaths.has(request.url) ? { 'Content-Security-Policy': mainnetPolicy } : {}),
                ...extraHeaders,
                'Content-Type': contentType,
                'Content-Length': bytes.length,
            });
            response.end(request.method === 'HEAD' ? undefined : bytes);
        };

        const address = server.address();
        const expectedHost = address && typeof address !== 'string' ? `127.0.0.1:${address.port}` : '';
        const hostHeaderCount = request.rawHeaders.filter((value, index) => index % 2 === 0 && value.toLowerCase() === 'host').length;
        if (hostHeaderCount !== 1 || request.headers.host !== expectedHost) {
            finish(403, 'Acceso local no válido.');
            return;
        }
        if ((request.headers.origin !== undefined && request.headers.origin !== `http://${expectedHost}`)
            || request.headers['sec-fetch-site'] === 'cross-site') {
            finish(403, 'Origen no permitido.');
            return;
        }
        if (request.method !== 'GET' && request.method !== 'HEAD') {
            finish(405, 'Método no permitido.', undefined, { Allow: 'GET, HEAD' });
            return;
        }
        if (request.url === '/artifact.json') {
            finish(200, artifactBody, 'application/json; charset=utf-8');
            return;
        }
        if (request.url === '/deployment-config.json') {
            finish(200, configBody, 'application/json; charset=utf-8');
            return;
        }
        if (request.url === '/wallet-config.json') {
            finish(200, walletConfigBody, 'application/json; charset=utf-8');
            return;
        }
        if (request.url === '/wallet-artifact.json') {
            if (walletArtifactBody === null) {
                finish(503, 'El contrato configurado para la billetera MX$ no está disponible.');
                return;
            }
            finish(200, walletArtifactBody, 'application/json; charset=utf-8');
            return;
        }
        if (request.url === '/mainnet-artifact.json') {
            if (mainnetArtifactBody === null) {
                finish(503, 'El contrato Mainnet de MX$ no está disponible o no corresponde al candidato preparado.');
                return;
            }
            finish(200, mainnetArtifactBody, 'application/json; charset=utf-8');
            return;
        }
        if (request.url === '/mainnet-config.json') {
            finish(200, mainnetConfigBody, 'application/json; charset=utf-8');
            return;
        }
        if (request.url === '/coinbase-sdk.js') {
            readFile(new URL('../node_modules/@base-org/account/dist/base-account.min.js', import.meta.url), (error, contents) => {
                if (error) {
                    finish(503, 'La conexión con Coinbase Wallet todavía no está disponible.');
                    return;
                }
                finish(200, contents, 'text/javascript; charset=utf-8');
            });
            return;
        }
        const file = publicFiles.get(request.url);
        if (!file) {
            finish(404, 'Recurso no disponible.');
            return;
        }
        readFile(new URL(`../web/${file[0]}`, import.meta.url), (error, contents) => {
            if (error) {
                finish(503, 'La página de despliegue todavía no está disponible.');
                return;
            }
            finish(200, contents, file[1], request.url === '/wallet.html' ? { 'Content-Security-Policy': walletPolicy } : {});
        });
    });
    server.headersTimeout = 10_000;
    server.requestTimeout = 10_000;
    return server;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    try {
        const server = createDeploymentServer();
        server.on('error', () => {
            console.error('No se pudo iniciar la página local de MX$ en el puerto 8787.');
            process.exitCode = 1;
        });
        server.listen(8787, '127.0.0.1', () => {
            console.log('MX$ · Feria: http://127.0.0.1:8787');
        });
    } catch {
        console.error('No se pudo cargar el contrato MX$ compilado. Ejecuta npm run build.');
        process.exitCode = 1;
    }
}
