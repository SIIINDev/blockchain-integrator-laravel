<?php

namespace App\Console\Commands;

use App\Enums\GateAssetType;
use App\Exceptions\RpcException;
use App\Models\Address;
use App\Models\Deposit;
use App\Models\Gate;
use App\Models\IndexerState;
use App\Services\EthRpcClient;
use App\Services\EthRpcClientFactory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class BlockchainIndex extends Command
{
    protected $signature = 'blockchain:index {--base_gate= : Base gate name (e.g. eth_sepolia)}';

    protected $description = 'Index incoming ETH and ERC-20 transactions for a base gate';

    private const REORG_ROLLBACK_DEPTH = 20;
    private const LOG_CHUNK_SIZE = 2000; // H5: batch getLogs in chunks

    // keccak256("Transfer(address,address,uint256)")
    private const TRANSFER_TOPIC = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    private EthRpcClientFactory $rpcFactory;

    public function handle(EthRpcClientFactory $rpcFactory): int
    {
        $this->rpcFactory = $rpcFactory;
        $gateName = $this->option('base_gate');
        if (!$gateName) {
            $this->error('--base_gate is required');
            return self::FAILURE;
        }

        // 1) Load base gate
        $baseGate = Gate::where('name', $gateName)
            ->where('asset_type', GateAssetType::NATIVE)
            ->first();

        if (!$baseGate) {
            $this->error("Base gate '{$gateName}' not found or is not NATIVE");
            return self::FAILURE;
        }

        // H2: Prevent parallel execution with advisory lock
        $lock = Cache::lock("indexer:{$baseGate->id}", 300);
        if (!$lock->get()) {
            $this->warn('Another indexer instance is running for this gate. Exiting.');
            return self::SUCCESS;
        }

        try {
            return $this->doIndex($baseGate);
        } finally {
            $lock->release();
        }
    }

    private function doIndex(Gate $baseGate): int
    {
        $rpc = $this->rpcFactory->make($baseGate->rpc_url);

        // 2) Get latest block from chain
        try {
            $latest = $rpc->getBlockNumber();
        } catch (RpcException $e) {
            Log::error("Indexer RPC error: {$e->getMessage()}");
            $this->error('RPC error: unable to get latest block');
            return self::FAILURE;
        }

        // 3) Calculate scan ceiling (only confirmed blocks)
        $scanTo = $latest - $baseGate->confirmations_required;
        if ($scanTo < 0) {
            $this->info('Chain too short for required confirmations. Nothing to do.');
            return self::SUCCESS;
        }

        // 4) Get or init indexer state
        $state = IndexerState::firstOrCreate(
            ['base_gate_id' => $baseGate->id],
            [
                'last_scanned_block' => $scanTo,
                'last_block_hash' => null,
                'updated_at' => now(),
            ]
        );

        if ($state->wasRecentlyCreated) {
            $this->info("Indexer state initialized at block {$scanTo}. Run again to start scanning.");
            return self::SUCCESS;
        }

        $fromBlock = $state->last_scanned_block + 1;
        if ($fromBlock > $scanTo) {
            $this->info("Already up to date (scanned to {$state->last_scanned_block}, chain at {$scanTo}).");
            return self::SUCCESS;
        }

        // Load our addresses into a lookup set (lowercase)
        $ourAddresses = Address::where('gate_id', $baseGate->id)
            ->pluck('id', 'address')
            ->mapWithKeys(fn ($id, $addr) => [strtolower($addr) => $id])
            ->all();

        if (empty($ourAddresses)) {
            $this->warn('No addresses registered for this gate. Skipping scan (block pointer NOT advanced).');
            return self::SUCCESS;
        }

        // Find the NATIVE asset gate (same as base gate for ETH)
        $nativeAssetGate = $baseGate;

        // Load ERC-20 child gates: [lowercase_contract => Gate]
        $erc20Gates = Gate::where('parent_gate_id', $baseGate->id)
            ->where('asset_type', GateAssetType::ERC20)
            ->whereNotNull('token_contract')
            ->get()
            ->keyBy(fn (Gate $g) => strtolower($g->token_contract));

        $this->info("Scanning blocks {$fromBlock} → {$scanTo} (" . ($scanTo - $fromBlock + 1) . " blocks)");
        if ($erc20Gates->isNotEmpty()) {
            $this->info("  ERC-20 tokens tracked: " . $erc20Gates->pluck('name')->implode(', '));
        }

        // H5: Pre-fetch ERC-20 logs for the entire range (batched, not per-block per-token)
        $erc20LogsByBlock = [];
        foreach ($erc20Gates as $contractLower => $erc20Gate) {
            for ($chunkStart = $fromBlock; $chunkStart <= $scanTo; $chunkStart += self::LOG_CHUNK_SIZE) {
                $chunkEnd = min($chunkStart + self::LOG_CHUNK_SIZE - 1, $scanTo);

                try {
                    $logs = $rpc->getLogs(
                        $chunkStart,
                        $chunkEnd,
                        $erc20Gate->token_contract,
                        [self::TRANSFER_TOPIC],
                    );
                } catch (RpcException $e) {
                    Log::error("getLogs failed for {$erc20Gate->name} blocks {$chunkStart}-{$chunkEnd}: {$e->getMessage()}");
                    $this->error("RPC getLogs error for {$erc20Gate->name}. Aborting.");
                    return self::FAILURE;
                }

                foreach ($logs as $log) {
                    // C2/H12: safe hex parsing for blockNumber
                    $logBlockNum = isset($log['blockNumber'])
                        ? EthRpcClient::hexToInt($log['blockNumber'])
                        : null;

                    if ($logBlockNum === null) {
                        Log::warning('ERC-20 log missing blockNumber, skipping', ['log' => $log]);
                        continue;
                    }

                    $erc20LogsByBlock[$logBlockNum][] = [
                        'gate' => $erc20Gate,
                        'log' => $log,
                    ];
                }
            }
        }

        $lastKnownHash = $state->last_block_hash;
        $depositsCreated = 0;

        // 5) Scan blocks
        for ($blockNum = $fromBlock; $blockNum <= $scanTo; $blockNum++) {
            try {
                $blockData = $rpc->getBlockByNumber($blockNum, true);
            } catch (RpcException $e) {
                Log::error("getBlockByNumber failed at block {$blockNum}: {$e->getMessage()}");
                $this->error("RPC error at block {$blockNum}");
                // Save progress up to previous block (include last_block_hash for reorg continuity)
                $state->update([
                    'last_scanned_block' => $blockNum - 1,
                    'last_block_hash' => $lastKnownHash,
                    'updated_at' => now(),
                ]);
                return self::FAILURE;
            }

            if ($blockData === null) {
                $this->warn("Block {$blockNum} returned null, stopping.");
                break;
            }

            $blockHash = $blockData['hash'];
            $parentHash = $blockData['parentHash'];

            // Reorg detection: verify parent_hash matches last known block hash
            if ($lastKnownHash !== null && $parentHash !== $lastKnownHash) {
                $this->warn("Reorg detected at block {$blockNum}! Expected parent {$lastKnownHash}, got {$parentHash}");

                $rollbackTo = $blockNum - 1 - self::REORG_ROLLBACK_DEPTH;
                if ($rollbackTo < 0) {
                    $rollbackTo = 0;
                }

                // H4 fix: delete deposits ABOVE rollbackTo (not >=)
                // rollbackTo is the last trusted block; deposits there are preserved.
                $allGateIds = $erc20Gates->pluck('id')->push($nativeAssetGate->id)->all();
                $deleted = Deposit::whereIn('asset_gate_id', $allGateIds)
                    ->where('block_number', '>', $rollbackTo)
                    ->delete();

                $this->warn("Rolled back to block {$rollbackTo}, deleted {$deleted} deposits. Re-run to rescan.");

                // H4 fix: try to fetch hash of rollback block for continuity
                $rollbackHash = null;
                try {
                    $rollbackBlock = $rpc->getBlockByNumber($rollbackTo, false);
                    $rollbackHash = $rollbackBlock['hash'] ?? null;
                } catch (RpcException) {
                    // Can't fetch — null is acceptable, just means next scan can't verify parent
                }

                $state->update([
                    'last_scanned_block' => $rollbackTo,
                    'last_block_hash' => $rollbackHash,
                    'updated_at' => now(),
                ]);

                return self::FAILURE;
            }

            // Process transactions — ETH native transfers
            $transactions = $blockData['transactions'] ?? [];
            foreach ($transactions as $tx) {
                // Skip contract creations (to is null)
                if (empty($tx['to'])) {
                    continue;
                }

                $toAddr = strtolower($tx['to']);

                if (!isset($ourAddresses[$toAddr])) {
                    continue;
                }

                // Convert hex value to decimal string via gmp (no float)
                $valueHex = $tx['value'] ?? '0x0';
                $amountBaseUnits = gmp_strval(gmp_init($valueHex, 16), 10);

                // Skip zero-value transactions
                if ($amountBaseUnits === '0') {
                    continue;
                }

                // Insert deposit, ignore duplicates (unique index will reject)
                try {
                    Deposit::create([
                        'asset_gate_id' => $nativeAssetGate->id,
                        'address_id' => $ourAddresses[$toAddr],
                        'tx_hash' => $tx['hash'],
                        'log_index' => 0,
                        'amount_base_units' => $amountBaseUnits,
                        'block_number' => $blockNum,
                        'block_hash' => $blockHash,
                        'from_address' => $tx['from'] ?? null,
                        'status' => 'CONFIRMED',
                    ]);
                    $depositsCreated++;
                } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                    // Duplicate — already indexed, skip
                }
            }

            // Process pre-fetched ERC-20 Transfer logs for this block (H5: no per-block RPC call)
            if (isset($erc20LogsByBlock[$blockNum])) {
                foreach ($erc20LogsByBlock[$blockNum] as $entry) {
                    $erc20Gate = $entry['gate'];
                    $log = $entry['log'];

                    // Transfer event: topics[1]=from, topics[2]=to, data=value
                    if (count($log['topics'] ?? []) < 3) {
                        continue;
                    }

                    // Decode "to" address from topics[2] (last 20 bytes of 32-byte word)
                    $toAddr = strtolower('0x' . substr($log['topics'][2], -40));

                    if (!isset($ourAddresses[$toAddr])) {
                        continue;
                    }

                    // Decode value from data field
                    $dataHex = $log['data'] ?? '0x0';
                    $amountBaseUnits = gmp_strval(gmp_init($dataHex, 16), 10);

                    if ($amountBaseUnits === '0') {
                        continue;
                    }

                    // H12/C2: safe hex parsing for logIndex with isset check
                    if (!isset($log['logIndex'])) {
                        Log::warning('ERC-20 log missing logIndex', [
                            'tx_hash' => $log['transactionHash'] ?? 'unknown',
                            'block' => $blockNum,
                        ]);
                        continue; // Skip — can't form unique key without logIndex
                    }
                    $logIndex = EthRpcClient::hexToInt($log['logIndex']);

                    try {
                        Deposit::create([
                            'asset_gate_id' => $erc20Gate->id,
                            'address_id' => $ourAddresses[$toAddr],
                            'tx_hash' => $log['transactionHash'],
                            'log_index' => $logIndex,
                            'amount_base_units' => $amountBaseUnits,
                            'block_number' => $blockNum,
                            'block_hash' => $blockHash,
                            'from_address' => '0x' . substr($log['topics'][1], -40),
                            'status' => 'CONFIRMED',
                        ]);
                        $depositsCreated++;
                    } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                        // Duplicate — skip
                    }
                }
            }

            $lastKnownHash = $blockHash;

            // Progress output every 100 blocks
            if (($blockNum - $fromBlock) % 100 === 0 && $blockNum !== $fromBlock) {
                $this->info("  ... block {$blockNum}");
            }
        }

        // 6) Update state
        $state->update([
            'last_scanned_block' => $scanTo,
            'last_block_hash' => $lastKnownHash,
            'updated_at' => now(),
        ]);

        $this->info("Done. Scanned to block {$scanTo}. Deposits created: {$depositsCreated}.");

        return self::SUCCESS;
    }
}
