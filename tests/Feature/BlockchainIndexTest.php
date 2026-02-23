<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Deposit;
use App\Models\Gate;
use App\Models\IndexerState;
use App\Services\EthRpcClient;
use App\Services\EthRpcClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlockchainIndexTest extends TestCase
{
    use RefreshDatabase;

    private Gate $ethGate;
    private Gate $usdcGate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\GateSeeder::class);
        $this->ethGate = Gate::where('name', 'eth_sepolia')->first();
        $this->usdcGate = Gate::where('name', 'usdc_sepolia')->first();
    }

    public function test_first_run_initializes_state(): void
    {
        $this->mockRpc(latestBlock: 100);

        $this->artisan('blockchain:index', ['--base_gate' => 'eth_sepolia'])
            ->assertSuccessful();

        $state = IndexerState::where('base_gate_id', $this->ethGate->id)->first();
        $this->assertNotNull($state);
        // scan_to = 100 - 12 = 88
        $this->assertEquals(88, $state->last_scanned_block);
    }

    public function test_indexes_native_eth_deposit(): void
    {
        $address = $this->createAddress('0xdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef');

        // Init state at block 50
        IndexerState::create([
            'base_gate_id' => $this->ethGate->id,
            'last_scanned_block' => 50,
            'last_block_hash' => '0x' . str_repeat('aa', 32),
        ]);

        $mockRpc = $this->mockRpc(latestBlock: 64);

        // Block 51: contains a native ETH tx to our address
        $mockRpc->shouldReceive('getBlockByNumber')
            ->with(51, true)
            ->andReturn([
                'hash' => '0x' . str_repeat('bb', 32),
                'parentHash' => '0x' . str_repeat('aa', 32),
                'transactions' => [
                    [
                        'hash' => '0x' . str_repeat('11', 32),
                        'to' => '0xdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef',
                        'from' => '0x' . str_repeat('ff', 20),
                        'value' => '0xde0b6b3a7640000', // 1 ETH in wei
                    ],
                ],
            ]);

        // Block 52: empty
        $mockRpc->shouldReceive('getBlockByNumber')
            ->with(52, true)
            ->andReturn([
                'hash' => '0x' . str_repeat('cc', 32),
                'parentHash' => '0x' . str_repeat('bb', 32),
                'transactions' => [],
            ]);

        // getLogs for ERC-20 returns empty (no ERC-20 deposits)
        $mockRpc->shouldReceive('getLogs')->andReturn([]);

        $this->artisan('blockchain:index', ['--base_gate' => 'eth_sepolia'])
            ->assertSuccessful();

        $deposit = Deposit::first();
        $this->assertNotNull($deposit);
        $this->assertEquals($this->ethGate->id, $deposit->asset_gate_id);
        $this->assertEquals($address->id, $deposit->address_id);
        $this->assertEquals('0x' . str_repeat('11', 32), $deposit->tx_hash);
        $this->assertEquals(0, $deposit->log_index);
        $this->assertEquals('1000000000000000000', $deposit->amount_base_units);
        $this->assertEquals(51, $deposit->block_number);
    }

    public function test_indexes_erc20_deposit(): void
    {
        $address = $this->createAddress('0xdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef');

        IndexerState::create([
            'base_gate_id' => $this->ethGate->id,
            'last_scanned_block' => 50,
            'last_block_hash' => '0x' . str_repeat('aa', 32),
        ]);

        $transferTopic = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
        $toTopic = '0x000000000000000000000000deadbeefdeadbeefdeadbeefdeadbeefdeadbeef';
        $fromTopic = '0x000000000000000000000000' . str_repeat('ff', 20);

        $mockRpc = $this->mockRpc(latestBlock: 64);

        // Block 51: empty native transactions
        $mockRpc->shouldReceive('getBlockByNumber')
            ->with(51, true)
            ->andReturn([
                'hash' => '0x' . str_repeat('bb', 32),
                'parentHash' => '0x' . str_repeat('aa', 32),
                'transactions' => [],
            ]);

        $mockRpc->shouldReceive('getBlockByNumber')
            ->with(52, true)
            ->andReturn([
                'hash' => '0x' . str_repeat('cc', 32),
                'parentHash' => '0x' . str_repeat('bb', 32),
                'transactions' => [],
            ]);

        // getLogs returns a Transfer event for our address
        $mockRpc->shouldReceive('getLogs')
            ->andReturn([
                [
                    'transactionHash' => '0x' . str_repeat('22', 32),
                    'blockNumber' => '0x33', // 51
                    'blockHash' => '0x' . str_repeat('bb', 32),
                    'logIndex' => '0x3',
                    'topics' => [
                        $transferTopic,
                        $fromTopic,
                        $toTopic,
                    ],
                    'data' => '0x' . str_pad(dechex(100000000), 64, '0', STR_PAD_LEFT), // 100 USDC (6 decimals)
                ],
            ]);

        $this->artisan('blockchain:index', ['--base_gate' => 'eth_sepolia'])
            ->assertSuccessful();

        $deposit = Deposit::first();
        $this->assertNotNull($deposit);
        $this->assertEquals($this->usdcGate->id, $deposit->asset_gate_id);
        $this->assertEquals(3, $deposit->log_index);
        $this->assertEquals('100000000', $deposit->amount_base_units);
    }

    public function test_skips_unknown_addresses(): void
    {
        // Register one address
        $this->createAddress('0xdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef');

        IndexerState::create([
            'base_gate_id' => $this->ethGate->id,
            'last_scanned_block' => 50,
            'last_block_hash' => '0x' . str_repeat('aa', 32),
        ]);

        $mockRpc = $this->mockRpc(latestBlock: 64);

        // Block 51: tx to a different (unknown) address
        $mockRpc->shouldReceive('getBlockByNumber')
            ->with(51, true)
            ->andReturn([
                'hash' => '0x' . str_repeat('bb', 32),
                'parentHash' => '0x' . str_repeat('aa', 32),
                'transactions' => [
                    [
                        'hash' => '0x' . str_repeat('33', 32),
                        'to' => '0x' . str_repeat('99', 20), // NOT our address
                        'from' => '0x' . str_repeat('ff', 20),
                        'value' => '0xde0b6b3a7640000',
                    ],
                ],
            ]);

        $mockRpc->shouldReceive('getBlockByNumber')
            ->with(52, true)
            ->andReturn([
                'hash' => '0x' . str_repeat('cc', 32),
                'parentHash' => '0x' . str_repeat('bb', 32),
                'transactions' => [],
            ]);

        $mockRpc->shouldReceive('getLogs')->andReturn([]);

        $this->artisan('blockchain:index', ['--base_gate' => 'eth_sepolia'])
            ->assertSuccessful();

        $this->assertEquals(0, Deposit::count());
    }

    public function test_reorg_detection_and_rollback(): void
    {
        $address = $this->createAddress('0xdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef');

        // Pre-existing deposit at block 45
        Deposit::create([
            'asset_gate_id' => $this->ethGate->id,
            'address_id' => $address->id,
            'tx_hash' => '0x' . str_repeat('44', 32),
            'log_index' => 0,
            'amount_base_units' => '1000000000000000000',
            'block_number' => 45,
            'block_hash' => '0x' . str_repeat('ee', 32),
            'status' => 'CONFIRMED',
        ]);

        IndexerState::create([
            'base_gate_id' => $this->ethGate->id,
            'last_scanned_block' => 50,
            'last_block_hash' => '0x' . str_repeat('aa', 32),
        ]);

        $mockRpc = $this->mockRpc(latestBlock: 64);

        // Block 51: parentHash MISMATCH (reorg!)
        $mockRpc->shouldReceive('getBlockByNumber')
            ->with(51, true)
            ->andReturn([
                'hash' => '0x' . str_repeat('xx', 32),
                'parentHash' => '0x' . str_repeat('ff', 32), // mismatch!
                'transactions' => [],
            ]);

        // Rollback block fetch (block 30 = 51-1-20)
        $mockRpc->shouldReceive('getBlockByNumber')
            ->with(30, false)
            ->andReturn([
                'hash' => '0x' . str_repeat('30', 32),
            ]);

        $mockRpc->shouldReceive('getLogs')->andReturn([]);

        $this->artisan('blockchain:index', ['--base_gate' => 'eth_sepolia'])
            ->assertFailed();

        $state = IndexerState::where('base_gate_id', $this->ethGate->id)->first();
        $this->assertEquals(30, $state->last_scanned_block);

        // Deposit at block 45 should be deleted (45 > 30)
        $this->assertEquals(0, Deposit::count());
    }

    public function test_duplicate_deposit_skipped(): void
    {
        $address = $this->createAddress('0xdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef');

        // Pre-existing deposit
        Deposit::create([
            'asset_gate_id' => $this->ethGate->id,
            'address_id' => $address->id,
            'tx_hash' => '0x' . str_repeat('11', 32),
            'log_index' => 0,
            'amount_base_units' => '1000000000000000000',
            'block_number' => 51,
            'block_hash' => '0x' . str_repeat('bb', 32),
            'status' => 'CONFIRMED',
        ]);

        IndexerState::create([
            'base_gate_id' => $this->ethGate->id,
            'last_scanned_block' => 50,
            'last_block_hash' => '0x' . str_repeat('aa', 32),
        ]);

        $mockRpc = $this->mockRpc(latestBlock: 64);

        // Block 51: same tx as the pre-existing deposit
        $mockRpc->shouldReceive('getBlockByNumber')
            ->with(51, true)
            ->andReturn([
                'hash' => '0x' . str_repeat('bb', 32),
                'parentHash' => '0x' . str_repeat('aa', 32),
                'transactions' => [
                    [
                        'hash' => '0x' . str_repeat('11', 32),
                        'to' => '0xdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef',
                        'from' => '0x' . str_repeat('ff', 20),
                        'value' => '0xde0b6b3a7640000',
                    ],
                ],
            ]);

        $mockRpc->shouldReceive('getBlockByNumber')
            ->with(52, true)
            ->andReturn([
                'hash' => '0x' . str_repeat('cc', 32),
                'parentHash' => '0x' . str_repeat('bb', 32),
                'transactions' => [],
            ]);

        $mockRpc->shouldReceive('getLogs')->andReturn([]);

        $this->artisan('blockchain:index', ['--base_gate' => 'eth_sepolia'])
            ->assertSuccessful();

        // Still only 1 deposit (duplicate was skipped)
        $this->assertEquals(1, Deposit::count());
    }

    // --- Helpers ---

    private function createAddress(string $addr): Address
    {
        return Address::create([
            'gate_id' => $this->ethGate->id,
            'account' => 0,
            'change' => 0,
            'address_index' => 0,
            'address' => $addr,
        ]);
    }

    private function mockRpc(int $latestBlock): \Mockery\MockInterface
    {
        $mockRpc = \Mockery::mock(EthRpcClient::class);
        $mockRpc->shouldReceive('getBlockNumber')->andReturn($latestBlock);

        // Default: allow any getBlockByNumber that's not explicitly mocked
        $mockRpc->shouldReceive('getBlockByNumber')->byDefault()->andReturn(null);

        $mockFactory = $this->mock(EthRpcClientFactory::class);
        $mockFactory->shouldReceive('make')->andReturn($mockRpc);

        return $mockRpc;
    }
}
