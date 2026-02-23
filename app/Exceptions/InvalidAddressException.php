<?php

namespace App\Exceptions;

/**
 * L2: Don't include the raw user address in the exception message.
 * The reason alone is sufficient for the client.
 */
class InvalidAddressException extends WalletServiceException
{
    public readonly string $reason;

    public function __construct(string $address, string $reason = 'Invalid address')
    {
        $this->reason = $reason;
        // Message omits the address to avoid leaking it in error responses
        parent::__construct("Invalid address: {$reason}");
    }
}
