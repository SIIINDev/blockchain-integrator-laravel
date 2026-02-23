<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GateSeeder extends Seeder
{
    public function run(): void
    {
        // H7: Use config() instead of env() — works after config:cache
        $rpcUrl = config('blockchain.eth_sepolia_rpc_url', 'https://rpc.sepolia.org');

        $ethGateId = DB::table('gates')->insertGetId([
            'name' => 'eth_sepolia',
            'rpc_url' => $rpcUrl,
            'chain_id' => 11155111,
            'confirmations_required' => 12,
            'parent_gate_id' => null,
            'asset_type' => 'NATIVE',
            'token_contract' => null,
            'token_decimals' => null,
            'wallet_gate_name' => 'ethereum',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // H8: Validate USDC contract before creating ERC20 gate
        $usdcContract = config('blockchain.usdc_sepolia_contract');

        if (empty($usdcContract)) {
            Log::warning('USDC_SEPOLIA_CONTRACT not configured — skipping usdc_sepolia gate.');
            $this->command?->warn('USDC_SEPOLIA_CONTRACT not set. Skipping usdc_sepolia gate.');
            return;
        }

        DB::table('gates')->insert([
            'name' => 'usdc_sepolia',
            'rpc_url' => null,
            'chain_id' => 11155111,
            'confirmations_required' => 12,
            'parent_gate_id' => $ethGateId,
            'asset_type' => 'ERC20',
            'token_contract' => $usdcContract,
            'token_decimals' => 6,
            'wallet_gate_name' => 'ethereum',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
