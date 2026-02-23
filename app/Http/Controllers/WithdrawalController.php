<?php

namespace App\Http\Controllers;

use App\Enums\GateAssetType;
use App\Enums\WithdrawalStatus;
use App\Exceptions\InvalidAddressException;
use App\Exceptions\RpcException;
use App\Exceptions\WalletServiceException;
use App\Http\Requests\WithdrawalRequest;
use App\Models\Gate;
use App\Models\Withdrawal;
use App\Services\EthRpcClientFactory;
use App\Services\WalletClient;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class WithdrawalController
{
    // Hot wallet derivation path
    private const ACCOUNT = 0;
    private const CHANGE = 0;
    private const ADDRESS_INDEX = 0;

    private const GAS_LIMIT_NATIVE = 21000;
    private const GAS_LIMIT_ERC20 = 90000; // L10: conservative estimate, covers most ERC-20 transfers
    private const MAX_FEE_PER_GAS_WEI = '30000000000';        // 30 gwei
    private const MAX_PRIORITY_FEE_PER_GAS_WEI = '1500000000'; // 1.5 gwei

    // ERC-20 transfer(address,uint256) selector
    private const TRANSFER_SELECTOR = 'a9059cbb';

    public function store(
        WithdrawalRequest $request,
        WalletClient $wallet,
        EthRpcClientFactory $rpcFactory, // H6: injected via DI
    ): JsonResponse {
        $validated = $request->validated();

        // 1) Find asset gate (reuse from request validation if available)
        $assetGate = $request->resolvedGate ?? Gate::where('name', $validated['asset_gate'])->firstOrFail();

        // 2) Validate to_address via Go service
        $walletGateName = $assetGate->wallet_gate_name ?? $assetGate->getBaseGate()->wallet_gate_name;

        try {
            $wallet->validateAddress($walletGateName, $validated['to_address']);
        } catch (InvalidAddressException $e) {
            // L2: generic message, no raw address in response
            return response()->json(['error' => 'Invalid destination address'], 422);
        } catch (WalletServiceException $e) {
            Log::error('Wallet service unavailable during address validation', ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Wallet service temporarily unavailable'], 502);
        }

        // 3) Determine decimals
        $decimals = $assetGate->asset_type === GateAssetType::ERC20
            ? $assetGate->token_decimals
            : 18;

        // 4) Convert amount → base units via bcmath (NO float)
        $amountBaseUnits = bcmul($validated['amount'], bcpow('10', (string) $decimals, 0), 0);

        // H10: reject zero-wei transactions
        if (bccomp($amountBaseUnits, '0', 0) <= 0) {
            return response()->json(['error' => 'Amount too small to convert to base units'], 422);
        }

        // 5) Determine BASE gate (for RPC and chain_id)
        $baseGate = $assetGate->getBaseGate();

        // H9: ERC20 must have token_contract configured
        if ($assetGate->asset_type === GateAssetType::ERC20 && empty($assetGate->token_contract)) {
            Log::error('ERC20 gate missing token_contract', ['gate' => $assetGate->name]);
            return response()->json(['error' => 'Internal configuration error'], 500);
        }

        // 6) Get hot wallet from_address (cached — deterministic address doesn't change)
        try {
            $fromAddress = Cache::remember("hot_wallet:{$walletGateName}", 3600, function () use ($wallet, $walletGateName) {
                return $wallet->createAddress(
                    $walletGateName,
                    self::ACCOUNT,
                    self::CHANGE,
                    self::ADDRESS_INDEX,
                );
            });
        } catch (WalletServiceException $e) {
            Log::error('Wallet service unavailable for address derivation', ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Wallet service temporarily unavailable'], 502);
        }

        // H6: create RPC client via factory (injectable/mockable)
        $rpc = $rpcFactory->make($baseGate->rpc_url);

        // 7) Build tx_params template (nonce will be filled inside lock)
        if ($assetGate->asset_type === GateAssetType::ERC20) {
            $txParamsTemplate = [
                'to' => $assetGate->token_contract,
                'value_wei' => '0',
                'data' => self::encodeTransferCalldata($validated['to_address'], $amountBaseUnits),
                'chain_id' => (int) $baseGate->chain_id,
                'gas_limit' => self::GAS_LIMIT_ERC20,
                'max_fee_per_gas_wei' => self::MAX_FEE_PER_GAS_WEI,
                'max_priority_fee_per_gas_wei' => self::MAX_PRIORITY_FEE_PER_GAS_WEI,
            ];
        } else {
            $txParamsTemplate = [
                'to' => $validated['to_address'],
                'value_wei' => $amountBaseUnits,
                'data' => '0x',
                'chain_id' => (int) $baseGate->chain_id,
                'gas_limit' => self::GAS_LIMIT_NATIVE,
                'max_fee_per_gas_wei' => self::MAX_FEE_PER_GAS_WEI,
                'max_priority_fee_per_gas_wei' => self::MAX_PRIORITY_FEE_PER_GAS_WEI,
            ];
        }

        // 8) C3: Create withdrawal with CREATED status (audit trail — always exists)
        $withdrawal = Withdrawal::create([
            'asset_gate_id' => $assetGate->id,
            'to_address' => $validated['to_address'],
            'amount' => $validated['amount'],
            'amount_base_units' => $amountBaseUnits,
            'status' => WithdrawalStatus::CREATED,
        ]);

        // 9) C1: Lock nonce → sign → broadcast atomically
        // Lock covers the entire nonce-sensitive window to prevent reuse.
        try {
            $result = Cache::lock("withdrawal:nonce:{$fromAddress}", 30)->block(10, function () use (
                $rpc, $wallet, $walletGateName, $fromAddress, $txParamsTemplate
            ) {
                // Get nonce INSIDE lock — serialized access prevents reuse
                $nonce = $rpc->getTransactionCount($fromAddress, 'pending');

                $txParams = array_merge($txParamsTemplate, ['nonce' => $nonce]);

                // Sign via Go wallet service
                $signed = $wallet->signTx(
                    $walletGateName,
                    self::ACCOUNT,
                    self::CHANGE,
                    self::ADDRESS_INDEX,
                    $txParams,
                );

                // Broadcast signed tx via RPC
                $rpc->sendRawTransaction($signed['signed_tx']);

                return $signed;
            });

            // Success: update to BROADCASTED
            $withdrawal->update([
                'tx_hash' => $result['tx_hash'],
                'signed_tx' => $result['signed_tx'],
                'status' => WithdrawalStatus::BROADCASTED,
            ]);
        } catch (LockTimeoutException $e) {
            // C3: no zombie — mark FAILED
            $withdrawal->update([
                'status' => WithdrawalStatus::FAILED,
                'error_message' => 'Nonce lock timeout',
            ]);
            return response()->json(['error' => 'Service busy, please retry'], 503);
        } catch (WalletServiceException $e) {
            // C3: signing failed — mark FAILED
            Log::error('Withdrawal signing failed', [
                'withdrawal_id' => $withdrawal->id,
                'error' => $e->getMessage(),
            ]);
            $withdrawal->update([
                'status' => WithdrawalStatus::FAILED,
                'error_message' => 'Signing failed',
            ]);
            // H1: generic message, no internal details
            return response()->json(['error' => 'Transaction signing failed'], 502);
        } catch (RpcException $e) {
            // C3: broadcast or nonce fetch failed — mark FAILED
            Log::error('Withdrawal RPC error', [
                'withdrawal_id' => $withdrawal->id,
                'error' => $e->getMessage(),
            ]);
            $withdrawal->update([
                'status' => WithdrawalStatus::FAILED,
                'error_message' => 'Broadcast failed',
            ]);
            // H1: generic message, no RPC URL leaked
            return response()->json(['error' => 'Transaction broadcast failed'], 502);
        }

        // 10) Response per spec (contract preserved)
        return response()->json([
            'id' => $withdrawal->id,
            'asset_gate' => $assetGate->name,
            'amount' => $withdrawal->amount,
            'amount_base_units' => $withdrawal->amount_base_units,
            'status' => $withdrawal->status->value,
            'tx_hash' => $withdrawal->tx_hash,
        ], 201);
    }

    /**
     * Encode ERC-20 transfer(address,uint256) calldata.
     *
     * 0xa9059cbb
     * + address padded to 32 bytes (left-padded with zeros)
     * + uint256 padded to 32 bytes (left-padded with zeros)
     */
    private static function encodeTransferCalldata(string $toAddress, string $amountBaseUnits): string
    {
        // Strip 0x prefix from address
        $addressHex = strtolower(substr($toAddress, 2));
        $addressPadded = str_pad($addressHex, 64, '0', STR_PAD_LEFT);

        // Convert decimal amount to hex, pad to 32 bytes
        $amountHex = self::decimalToHex($amountBaseUnits);
        $amountPadded = str_pad($amountHex, 64, '0', STR_PAD_LEFT);

        return '0x' . self::TRANSFER_SELECTOR . $addressPadded . $amountPadded;
    }

    /**
     * Convert a decimal string to hex without float.
     */
    private static function decimalToHex(string $decimal): string
    {
        if ($decimal === '0') {
            return '0';
        }

        $hex = '';
        $remaining = $decimal;

        while (bccomp($remaining, '0') > 0) {
            $mod = bcmod($remaining, '16');
            $hex = dechex((int) $mod) . $hex;
            $remaining = bcdiv($remaining, '16', 0);
        }

        return $hex;
    }
}
