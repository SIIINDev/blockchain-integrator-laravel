<?php

namespace Tests\Feature;

use App\Enums\WithdrawalStatus;
use App\Models\Gate;
use App\Models\Withdrawal;
use App\Services\EthRpcClient;
use App\Services\EthRpcClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * H3: Confirmations check before CONFIRMED.
 * C4: block_number/block_hash saved on confirmation.
 */
class WithdrawalsSyncStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\GateSeeder::class);
    }

    /**
     * H3: Receipt exists but insufficient confirmations → stays BROADCASTED.
     */
    public function test_insufficient_confirmations_stays_broadcasted(): void
    {
        $gate = Gate::where('name', 'eth_sepolia')->first();

        $withdrawal = Withdrawal::create([
            'asset_gate_id' => $gate->id,
            'to_address' => '0x70997970C51812dc3A010C7d01b50e0d17dc79C8',
            'amount' => '0.001',
            'amount_base_units' => '1000000000000000',
            'status' => WithdrawalStatus::BROADCASTED,
            'tx_hash' => '0x' . str_repeat('ab', 32),
        ]);

        $mockRpc = \Mockery::mock(EthRpcClient::class);
        $mockRpc->shouldReceive('getTransactionReceipt')
            ->once()
            ->andReturn([
                'status' => '0x1',
                'blockNumber' => '0x64',  // block 100
                'blockHash' => '0x' . str_repeat('cc', 32),
            ]);
        $mockRpc->shouldReceive('getBlockNumber')
            ->once()
            ->andReturn(102); // Only 2 confirmations, need 12

        $mockFactory = $this->mock(EthRpcClientFactory::class);
        $mockFactory->shouldReceive('make')->andReturn($mockRpc);

        $this->artisan('withdrawals:sync-status')
            ->assertExitCode(0);

        $withdrawal->refresh();
        $this->assertEquals(WithdrawalStatus::BROADCASTED, $withdrawal->status);
        $this->assertNull($withdrawal->block_number);
    }

    /**
     * H3+C4: Sufficient confirmations → CONFIRMED with block_number/block_hash.
     */
    public function test_sufficient_confirmations_confirms_with_block_data(): void
    {
        $gate = Gate::where('name', 'eth_sepolia')->first();
        $blockHash = '0x' . str_repeat('cc', 32);

        $withdrawal = Withdrawal::create([
            'asset_gate_id' => $gate->id,
            'to_address' => '0x70997970C51812dc3A010C7d01b50e0d17dc79C8',
            'amount' => '0.001',
            'amount_base_units' => '1000000000000000',
            'status' => WithdrawalStatus::BROADCASTED,
            'tx_hash' => '0x' . str_repeat('ab', 32),
        ]);

        $mockRpc = \Mockery::mock(EthRpcClient::class);
        $mockRpc->shouldReceive('getTransactionReceipt')
            ->once()
            ->andReturn([
                'status' => '0x1',
                'blockNumber' => '0x64',  // block 100
                'blockHash' => $blockHash,
            ]);
        $mockRpc->shouldReceive('getBlockNumber')
            ->once()
            ->andReturn(112); // 12 confirmations, exactly enough

        $mockFactory = $this->mock(EthRpcClientFactory::class);
        $mockFactory->shouldReceive('make')->andReturn($mockRpc);

        $this->artisan('withdrawals:sync-status')
            ->assertExitCode(0);

        $withdrawal->refresh();
        $this->assertEquals(WithdrawalStatus::CONFIRMED, $withdrawal->status);
        $this->assertEquals(100, $withdrawal->block_number); // C4: saved
        $this->assertEquals($blockHash, $withdrawal->block_hash); // C4: saved
    }

    /**
     * C4: Reverted tx → FAILED with block data and error_message.
     */
    public function test_reverted_tx_marked_failed_with_block_data(): void
    {
        $gate = Gate::where('name', 'eth_sepolia')->first();
        $blockHash = '0x' . str_repeat('dd', 32);

        $withdrawal = Withdrawal::create([
            'asset_gate_id' => $gate->id,
            'to_address' => '0x70997970C51812dc3A010C7d01b50e0d17dc79C8',
            'amount' => '0.001',
            'amount_base_units' => '1000000000000000',
            'status' => WithdrawalStatus::BROADCASTED,
            'tx_hash' => '0x' . str_repeat('ab', 32),
        ]);

        $mockRpc = \Mockery::mock(EthRpcClient::class);
        $mockRpc->shouldReceive('getTransactionReceipt')
            ->once()
            ->andReturn([
                'status' => '0x0',     // reverted
                'blockNumber' => '0x64',
                'blockHash' => $blockHash,
            ]);

        $mockFactory = $this->mock(EthRpcClientFactory::class);
        $mockFactory->shouldReceive('make')->andReturn($mockRpc);

        $this->artisan('withdrawals:sync-status')
            ->assertExitCode(0);

        $withdrawal->refresh();
        $this->assertEquals(WithdrawalStatus::FAILED, $withdrawal->status);
        $this->assertEquals(100, $withdrawal->block_number);
        $this->assertEquals($blockHash, $withdrawal->block_hash);
        $this->assertEquals('Transaction reverted on-chain', $withdrawal->error_message);
    }

    /**
     * Pending tx (no receipt) → stays BROADCASTED.
     */
    public function test_pending_tx_stays_broadcasted(): void
    {
        $gate = Gate::where('name', 'eth_sepolia')->first();

        $withdrawal = Withdrawal::create([
            'asset_gate_id' => $gate->id,
            'to_address' => '0x70997970C51812dc3A010C7d01b50e0d17dc79C8',
            'amount' => '0.001',
            'amount_base_units' => '1000000000000000',
            'status' => WithdrawalStatus::BROADCASTED,
            'tx_hash' => '0x' . str_repeat('ab', 32),
        ]);

        $mockRpc = \Mockery::mock(EthRpcClient::class);
        $mockRpc->shouldReceive('getTransactionReceipt')
            ->once()
            ->andReturn(null); // Still pending

        $mockFactory = $this->mock(EthRpcClientFactory::class);
        $mockFactory->shouldReceive('make')->andReturn($mockRpc);

        $this->artisan('withdrawals:sync-status')
            ->assertExitCode(0);

        $withdrawal->refresh();
        $this->assertEquals(WithdrawalStatus::BROADCASTED, $withdrawal->status);
    }
}
