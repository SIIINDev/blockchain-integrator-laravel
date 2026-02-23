<?php

namespace App\Console\Commands;

use App\Enums\WithdrawalStatus;
use App\Exceptions\RpcException;
use App\Models\Withdrawal;
use App\Services\EthRpcClient;
use App\Services\EthRpcClientFactory;
use Illuminate\Console\Command;

class WithdrawalsSyncStatus extends Command
{
    protected $signature = 'withdrawals:sync-status {--limit=100 : Max withdrawals to check per run}';

    protected $description = 'Check BROADCASTED withdrawals against RPC and update to CONFIRMED/FAILED';

    private EthRpcClientFactory $rpcFactory;

    public function handle(EthRpcClientFactory $rpcFactory): int
    {
        $this->rpcFactory = $rpcFactory;
        $limit = (int) $this->option('limit');

        $withdrawals = Withdrawal::where('status', WithdrawalStatus::BROADCASTED)
            ->whereNotNull('tx_hash')
            ->with('assetGate.parent') // eager load for rpc_url + confirmations
            ->oldest()
            ->limit($limit)
            ->get();

        if ($withdrawals->isEmpty()) {
            $this->info('No BROADCASTED withdrawals to sync.');
            return self::SUCCESS;
        }

        $this->info("Checking {$withdrawals->count()} withdrawals...");

        // Cache RPC clients and latest block per rpc_url
        $rpcClients = [];
        $latestBlocks = [];
        $confirmed = 0;
        $failed = 0;
        $pending = 0;
        $errors = 0;

        foreach ($withdrawals as $withdrawal) {
            $baseGate = $withdrawal->assetGate->getBaseGate();
            $rpcUrl = $baseGate->rpc_url;

            if (empty($rpcUrl)) {
                $this->warn("  [{$withdrawal->id}] No rpc_url for gate {$baseGate->name}, skipping.");
                $errors++;
                continue;
            }

            if (!isset($rpcClients[$rpcUrl])) {
                $rpcClients[$rpcUrl] = $this->rpcFactory->make($rpcUrl);
            }

            $rpc = $rpcClients[$rpcUrl];

            try {
                $receipt = $rpc->getTransactionReceipt($withdrawal->tx_hash);
            } catch (RpcException $e) {
                $this->error("  [{$withdrawal->id}] RPC error: receipt fetch failed");
                $errors++;
                continue;
            }

            if ($receipt === null) {
                $pending++;
                continue;
            }

            $status = $receipt['status'] ?? null;

            // C4: Extract block data from receipt
            $blockNumber = isset($receipt['blockNumber'])
                ? EthRpcClient::hexToInt($receipt['blockNumber'])
                : null;
            $blockHash = $receipt['blockHash'] ?? null;

            if ($status === '0x1') {
                // H3: Check confirmations_required before confirming (reorg safety)
                $confirmations = $baseGate->confirmations_required ?? 12;

                if ($blockNumber === null) {
                    // Malformed receipt: success but no blockNumber — can't verify depth, skip
                    $this->warn("  [{$withdrawal->id}] Receipt has status=0x1 but missing blockNumber, skipping.");
                    $errors++;
                    continue;
                }

                // Cache latest block per RPC URL (one call per URL per run)
                if (!isset($latestBlocks[$rpcUrl])) {
                    try {
                        $latestBlocks[$rpcUrl] = $rpc->getBlockNumber();
                    } catch (RpcException $e) {
                        $this->error("  [{$withdrawal->id}] RPC error: can't get latest block");
                        $errors++;
                        continue;
                    }
                }

                $depth = $latestBlocks[$rpcUrl] - $blockNumber;

                if ($depth < $confirmations) {
                    // Not enough confirmations yet — leave as BROADCASTED
                    $pending++;
                    continue;
                }

                // C4: Save block data + confirm
                $withdrawal->update([
                    'status' => WithdrawalStatus::CONFIRMED,
                    'block_number' => $blockNumber,
                    'block_hash' => $blockHash,
                ]);
                $confirmed++;
                $this->line("  [{$withdrawal->id}] {$withdrawal->tx_hash} → CONFIRMED (block {$blockNumber})");
            } elseif ($status === '0x0') {
                // C4: Save block data + mark failed
                $withdrawal->update([
                    'status' => WithdrawalStatus::FAILED,
                    'block_number' => $blockNumber,
                    'block_hash' => $blockHash,
                    'error_message' => 'Transaction reverted on-chain',
                ]);
                $failed++;
                $this->line("  [{$withdrawal->id}] {$withdrawal->tx_hash} → FAILED (reverted)");
            } else {
                $this->warn("  [{$withdrawal->id}] Unknown receipt status: {$status}");
                $errors++;
            }
        }

        $this->info("Done. Confirmed: {$confirmed}, Failed: {$failed}, Pending: {$pending}, Errors: {$errors}");

        return self::SUCCESS;
    }
}
