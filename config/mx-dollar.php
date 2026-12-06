<?php

$chainId = (int) env('MX_DOLLAR_CHAIN_ID', 84532);
$networks = [
    84532 => ['network' => 'base-sepolia', 'network_name' => 'Base Sepolia', 'rpc_url' => 'https://sepolia.base.org', 'explorer_url' => 'https://sepolia.basescan.org', 'testnet' => true],
    8453 => ['network' => 'base-mainnet', 'network_name' => 'Base Mainnet', 'rpc_url' => 'https://mainnet.base.org', 'explorer_url' => 'https://basescan.org', 'testnet' => false],
];

return [
    'project_symbol' => 'MX$',
    'economics' => [
        'model' => 'variable_price_payments',
        'utility' => 'user_and_merchant_payments',
        'priceType' => 'variable',
        'peg' => null,
        'reserveBacked' => false,
        'guaranteedRedemption' => false,
        'marketPrice' => null,
        'fiatCurrency' => null,
        'legacySimulationsReadOnly' => true,
    ],
    ...($networks[$chainId] ?? ['network' => null, 'network_name' => 'Red no admitida', 'rpc_url' => null, 'explorer_url' => null, 'testnet' => null]),
    'chain_id' => $chainId,
    'contract_address' => env('MX_DOLLAR_CONTRACT_ADDRESS'),
    'decimals' => 6,
    'deployment_block' => env('MX_DOLLAR_DEPLOYMENT_BLOCK'),
    'testnet_contract_address' => env('MX_DOLLAR_TESTNET_CONTRACT_ADDRESS'),
    'testnet_deployment_block' => env('MX_DOLLAR_TESTNET_DEPLOYMENT_BLOCK'),
    'deployment_url' => env('MX_DOLLAR_DEPLOYMENT_URL', 'http://127.0.0.1:8787'),
    'openssl_config' => env('MX_DOLLAR_OPENSSL_CONFIG', PHP_OS_FAMILY === 'Windows' ? dirname(PHP_BINARY).'/extras/ssl/openssl.cnf' : null),
];
