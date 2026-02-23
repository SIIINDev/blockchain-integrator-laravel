<?php

namespace App\Http\Controllers;

use App\Enums\GateAssetType;
use App\Exceptions\WalletServiceException;
use App\Http\Requests\AddressRequest;
use App\Models\Address;
use App\Models\Gate;
use App\Services\WalletClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class AddressController
{
    public function store(AddressRequest $request, WalletClient $wallet): JsonResponse
    {
        $validated = $request->validated();

        $gate = Gate::where('name', $validated['base_gate'])->firstOrFail();

        if ($gate->asset_type !== GateAssetType::NATIVE) {
            return response()->json([
                'error' => 'Addresses can only be created for BASE (NATIVE) gates',
            ], 422);
        }

        $walletGateName = $gate->wallet_gate_name ?? $gate->name;

        // Check uniqueness before calling Go service
        $exists = Address::where('gate_id', $gate->id)
            ->where('account', $validated['account'])
            ->where('change', $validated['change'])
            ->where('address_index', $validated['address_index'])
            ->exists();

        if ($exists) {
            $existing = Address::where('gate_id', $gate->id)
                ->where('account', $validated['account'])
                ->where('change', $validated['change'])
                ->where('address_index', $validated['address_index'])
                ->first();

            return response()->json([
                'id' => $existing->id,
                'gate' => $gate->name,
                'account' => $existing->account,
                'change' => $existing->change,
                'address_index' => $existing->address_index,
                'address' => $existing->address,
            ], 200);
        }

        try {
            $address = $wallet->createAddress(
                $walletGateName,
                $validated['account'],
                $validated['change'],
                $validated['address_index'],
            );
        } catch (WalletServiceException $e) {
            Log::error('Wallet service unavailable for address creation', ['error' => $e->getMessage()]);
            return response()->json(['error' => 'Wallet service temporarily unavailable'], 502);
        }

        $record = Address::create([
            'gate_id' => $gate->id,
            'account' => $validated['account'],
            'change' => $validated['change'],
            'address_index' => $validated['address_index'],
            'address' => $address,
        ]);

        return response()->json([
            'id' => $record->id,
            'gate' => $gate->name,
            'account' => $record->account,
            'change' => $record->change,
            'address_index' => $record->address_index,
            'address' => $record->address,
        ], 201);
    }
}
