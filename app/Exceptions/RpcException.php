<?php

namespace App\Exceptions;

use RuntimeException;

class RpcException extends RuntimeException
{
    public readonly ?int $rpcCode;
    public readonly ?string $rpcData;

    public function __construct(string $message, ?int $rpcCode = null, ?string $rpcData = null, ?\Throwable $previous = null)
    {
        $this->rpcCode = $rpcCode;
        $this->rpcData = $rpcData;
        parent::__construct($message, 0, $previous);
    }
}
