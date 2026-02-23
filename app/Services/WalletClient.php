<?php

namespace App\Services;

use App\Exceptions\InvalidAddressException;
use App\Exceptions\WalletServiceException;
use Illuminate\Support\Facades\Http;

class WalletClient
{
    private string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = rtrim(config('services.wallet.url'), '/');
    }

    /**
     * POST /api/v1/createaddress
     *
     * @return string Ethereum address (0x...)
     */
    public function createAddress(string $gate, int $account, int $change, int $addressIndex): string
    {
        $data = $this->post('/api/v1/createaddress', [
            'gate' => $gate,
            'account' => $account,
            'change' => $change,
            'address_index' => $addressIndex,
        ]);

        return $data['address'];
    }

    /**
     * POST /api/v1/validateaddress
     *
     * @return true on valid address
     * @throws InvalidAddressException on invalid address
     */
    public function validateAddress(string $gate, string $address): bool
    {
        $data = $this->post('/api/v1/validateaddress', [
            'gate' => $gate,
            'address' => $address,
        ]);

        if (empty($data['valid'])) {
            throw new InvalidAddressException(
                $address,
                $data['reason'] ?? 'Validation failed'
            );
        }

        return true;
    }

    /**
     * POST /api/v1/tx
     *
     * @param array $txParams {to, value_wei, data, nonce, chain_id, gas_limit, max_fee_per_gas_wei, max_priority_fee_per_gas_wei}
     * @return array {signed_tx: string, tx_hash: string}
     */
    public function signTx(string $gate, int $account, int $change, int $addressIndex, array $txParams): array
    {
        $data = $this->post('/api/v1/tx', [
            'gate' => $gate,
            'account' => $account,
            'change' => $change,
            'address_index' => $addressIndex,
            'tx_params' => $txParams,
        ]);

        return [
            'signed_tx' => $data['signed_tx'],
            'tx_hash' => $data['tx_hash'],
        ];
    }

    /**
     * @throws WalletServiceException
     */
    private function post(string $path, array $body): array
    {
        try {
            $response = Http::baseUrl($this->baseUrl)
                ->timeout(10)
                ->acceptJson()
                ->post($path, $body);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new WalletServiceException("Wallet service unavailable: {$e->getMessage()}", 0, $e);
        }

        if ($response->failed()) {
            $error = $response->json('error') ?? $response->body();
            throw new WalletServiceException("Wallet service error [{$response->status()}]: {$error}");
        }

        return $response->json();
    }
}
