import { defineConfig } from 'hardhat/config';

export default defineConfig({
    paths: {
        sources: './src',
        tests: './test',
    },
    solidity: {
        version: '0.8.30',
        preferWasm: true,
        settings: {
            optimizer: { enabled: true, runs: 200 },
            evmVersion: 'cancun',
        },
    },
    networks: {
        local: {
            type: 'edr-simulated',
            chainType: 'op',
            chainId: 31337,
        },
        baseSepolia: {
            type: 'http',
            chainType: 'op',
            chainId: 84532,
            url: 'https://sepolia.base.org',
            accounts: [],
        },
    },
    test: {
        solidity: {
            fuzz: { runs: 256 },
        },
    },
});
