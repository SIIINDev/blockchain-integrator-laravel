<?php

// H7: Use config() instead of env() in seeders and runtime code.
// env() breaks after config:cache.

return [
    'eth_sepolia_rpc_url' => env('ETH_SEPOLIA_RPC_URL', 'https://rpc.sepolia.org'),
    'usdc_sepolia_contract' => env('USDC_SEPOLIA_CONTRACT', '0x1c7D4B196Cb0C7B01d743Fbc6116a902379C7238'),
];
