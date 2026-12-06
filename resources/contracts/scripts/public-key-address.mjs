import { ECDH } from 'node:crypto';
import { pathToFileURL } from 'node:url';
import { keccak_256 } from '@noble/hashes/sha3';

export function publicKeyAddress(publicKey) {
    if (typeof publicKey !== 'string' || ! /^(?:0x)?04[0-9a-fA-F]{128}$/.test(publicKey)) {
        throw new Error('Se requiere una clave pública secp256k1 sin comprimir.');
    }
    const key = Buffer.from(publicKey.replace(/^0x/, ''), 'hex');
    const validated = ECDH.convertKey(key, 'secp256k1', undefined, undefined, 'uncompressed');
    return `0x${Buffer.from(keccak_256(validated.subarray(1))).subarray(-20).toString('hex')}`;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    try {
        let input = '';
        for await (const chunk of process.stdin) {
            input += chunk;
            if (input.length > 134) {
                throw new Error('Clave pública demasiado larga.');
            }
        }
        process.stdout.write(publicKeyAddress(input.trim()));
    } catch {
        process.stderr.write('No se pudo derivar la dirección pública.\n');
        process.exitCode = 1;
    }
}
