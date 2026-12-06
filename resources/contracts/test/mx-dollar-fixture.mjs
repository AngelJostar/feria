import { readFileSync } from 'node:fs';

export const CONTRACT_ADDRESS = '0x4444444444444444444444444444444444444444';
export const LEGACY_CONTRACT_ADDRESS = '0x467f85f4210b285f27a00f82a6d7d4f88770656d';

export function sponsoredFixture() {
    const captured = readFileSync(new URL('./sponsored-grant.json', import.meta.url), 'utf8');
    const synthetic = captured.replaceAll(LEGACY_CONTRACT_ADDRESS.slice(2), CONTRACT_ADDRESS.slice(2));
    return { ...JSON.parse(synthetic), contractAddress: CONTRACT_ADDRESS };
}
