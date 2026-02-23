<?php

namespace App\Services;

/**
 * H6: Factory for EthRpcClient — enables DI and mocking in tests.
 *
 * EthRpcClient requires a runtime rpc_url (from the gate's DB record),
 * so a factory pattern is the cleanest way to make it injectable.
 */
class EthRpcClientFactory
{
    public function make(string $rpcUrl): EthRpcClient
    {
        return new EthRpcClient($rpcUrl);
    }
}
