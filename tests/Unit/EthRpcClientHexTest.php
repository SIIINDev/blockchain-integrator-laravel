<?php

namespace Tests\Unit;

use App\Services\EthRpcClient;
use PHPUnit\Framework\TestCase;

/**
 * C2: Verify hexToInt handles all cases safely without hexdec() float overflow.
 */
class EthRpcClientHexTest extends TestCase
{
    public function test_hexToInt_zero(): void
    {
        $this->assertEquals(0, EthRpcClient::hexToInt('0x0'));
        $this->assertEquals(0, EthRpcClient::hexToInt('0'));
        $this->assertEquals(0, EthRpcClient::hexToInt('0x'));
    }

    public function test_hexToInt_small_values(): void
    {
        $this->assertEquals(1, EthRpcClient::hexToInt('0x1'));
        $this->assertEquals(255, EthRpcClient::hexToInt('0xff'));
        $this->assertEquals(256, EthRpcClient::hexToInt('0x100'));
    }

    public function test_hexToInt_without_prefix(): void
    {
        $this->assertEquals(255, EthRpcClient::hexToInt('ff'));
        $this->assertEquals(16, EthRpcClient::hexToInt('10'));
    }

    public function test_hexToInt_block_number(): void
    {
        // Typical Sepolia block: 5_000_000 = 0x4C4B40
        $this->assertEquals(5000000, EthRpcClient::hexToInt('0x4C4B40'));
    }

    public function test_hexToInt_large_value(): void
    {
        // 0xffffffffffff = 281_474_976_710_655 — fits in 64-bit int
        // hexdec() would return float; hexToInt must return exact int.
        $this->assertEquals(281474976710655, EthRpcClient::hexToInt('0xffffffffffff'));
    }

    public function test_hexToInt_nonce(): void
    {
        $this->assertEquals(42, EthRpcClient::hexToInt('0x2a'));
    }

    public function test_hexToInt_log_index(): void
    {
        // logIndex = 0x0 is common for first log in a tx
        $this->assertEquals(0, EthRpcClient::hexToInt('0x0'));
        // logIndex = 0x3 = 3
        $this->assertEquals(3, EthRpcClient::hexToInt('0x3'));
    }

    public function test_hexToInt_uppercase(): void
    {
        $this->assertEquals(255, EthRpcClient::hexToInt('0xFF'));
        $this->assertEquals(255, EthRpcClient::hexToInt('0XFF'));
    }
}
