<?php

namespace App\Services;

use App\Exceptions\RpcException;
use Illuminate\Support\Facades\Http;

class EthRpcClient
{
    private string $rpcUrl;
    private int $requestId = 1;

    public function __construct(string $rpcUrl)
    {
        $this->rpcUrl = $rpcUrl;
    }

    /**
     * Raw JSON-RPC call.
     *
     * @return mixed result field from JSON-RPC response
     * @throws RpcException
     */
    public function rpc(string $method, array $params = []): mixed
    {
        try {
            $response = Http::timeout(15)
                ->acceptJson()
                ->post($this->rpcUrl, [
                    'jsonrpc' => '2.0',
                    'id' => $this->requestId++,
                    'method' => $method,
                    'params' => $params,
                ]);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            // H1: Keep URL in exception for server-side logging; callers must NOT expose to clients
            throw new RpcException("RPC unavailable ({$this->rpcUrl}): {$e->getMessage()}", previous: $e);
        }

        if ($response->failed()) {
            throw new RpcException("RPC HTTP error [{$response->status()}] on {$this->rpcUrl}");
        }

        $json = $response->json();

        if (isset($json['error'])) {
            $rpcCode = isset($json['error']['code']) ? (int) $json['error']['code'] : null;
            $rpcData = isset($json['error']['data']) ? (string) $json['error']['data'] : null;
            throw new RpcException(
                $json['error']['message'] ?? 'Unknown RPC error',
                $rpcCode,
                $rpcData,
            );
        }

        return $json['result'] ?? null;
    }

    /**
     * C2: Safe hex-to-int conversion using GMP. Strips '0x' prefix.
     * Avoids hexdec() which returns float for values > PHP_INT_MAX.
     */
    public static function hexToInt(string $hex): int
    {
        $clean = $hex;
        if (str_starts_with($hex, '0x') || str_starts_with($hex, '0X')) {
            $clean = substr($hex, 2);
        }

        if ($clean === '' || $clean === '0') {
            return 0;
        }

        return gmp_intval(gmp_init($clean, 16));
    }

    /**
     * eth_blockNumber → int
     * C2: uses hexToInt instead of hexdec
     */
    public function getBlockNumber(): int
    {
        $hex = $this->rpc('eth_blockNumber');

        return self::hexToInt($hex);
    }

    /**
     * eth_getBlockByNumber → array|null
     */
    public function getBlockByNumber(int $number, bool $fullTx = true): ?array
    {
        return $this->rpc('eth_getBlockByNumber', [
            '0x' . dechex($number),
            $fullTx,
        ]);
    }

    /**
     * eth_getTransactionCount → int (nonce)
     * C2: uses hexToInt instead of hexdec
     */
    public function getTransactionCount(string $address, string $tag = 'pending'): int
    {
        $hex = $this->rpc('eth_getTransactionCount', [$address, $tag]);

        return self::hexToInt($hex);
    }

    /**
     * eth_sendRawTransaction → tx hash
     */
    public function sendRawTransaction(string $signedTx): string
    {
        return $this->rpc('eth_sendRawTransaction', [$signedTx]);
    }

    /**
     * eth_getTransactionReceipt → array|null
     *
     * Returns null if tx is still pending (no receipt yet).
     * receipt.status: "0x1" = success, "0x0" = reverted.
     */
    public function getTransactionReceipt(string $txHash): ?array
    {
        return $this->rpc('eth_getTransactionReceipt', [$txHash]);
    }

    /**
     * eth_getLogs → array of log objects
     */
    public function getLogs(int $fromBlock, int $toBlock, ?string $address = null, array $topics = []): array
    {
        $filter = [
            'fromBlock' => '0x' . dechex($fromBlock),
            'toBlock' => '0x' . dechex($toBlock),
        ];

        if ($address !== null) {
            $filter['address'] = $address;
        }

        if (!empty($topics)) {
            $filter['topics'] = $topics;
        }

        return $this->rpc('eth_getLogs', [$filter]) ?? [];
    }
}
