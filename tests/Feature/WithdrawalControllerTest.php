<?php

namespace Tests\Feature;

use App\Enums\WithdrawalStatus;
use App\Exceptions\RpcException;
use App\Exceptions\WalletServiceException;
use App\Models\Gate;
use App\Models\Withdrawal;
use App\Services\EthRpcClient;
use App\Services\EthRpcClientFactory;
use App\Services\WalletClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WithdrawalControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\GateSeeder::class);
    }

    /**
     * Test: successful withdrawal → BROADCASTED, tx_hash present.
     */
    public function test_successful_withdrawal(): void
    {
        $this->mockWallet(signResult: [
            'tx_hash' => '0x' . str_repeat('ab', 32),
            'signed_tx' => '0x' . str_repeat('cd', 100),
        ]);
        $this->mockRpcFactory(nonce: 0);

        $response = $this->postJson('/api/withdrawals', [
            'asset_gate' => 'eth_sepolia',
            'to_address' => '0x70997970C51812dc3A010C7d01b50e0d17dc79C8',
            'amount' => '0.001',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure(['id', 'asset_gate', 'amount', 'amount_base_units', 'status', 'tx_hash'])
            ->assertJson([
                'status' => 'BROADCASTED',
                'asset_gate' => 'eth_sepolia',
                'amount' => '0.001',
                'amount_base_units' => '1000000000000000',
            ]);

        // Verify DB state
        $withdrawal = Withdrawal::first();
        $this->assertEquals(WithdrawalStatus::BROADCASTED, $withdrawal->status);
        $this->assertNotNull($withdrawal->tx_hash);
    }

    /**
     * C3: Signing failure → withdrawal marked FAILED (no zombie CREATED).
     */
    public function test_signing_failure_marks_withdrawal_failed(): void
    {
        $this->mockWallet(signThrows: new WalletServiceException('signing error'));
        $this->mockRpcFactory(nonce: 5);

        $response = $this->postJson('/api/withdrawals', [
            'asset_gate' => 'eth_sepolia',
            'to_address' => '0x70997970C51812dc3A010C7d01b50e0d17dc79C8',
            'amount' => '0.001',
        ]);

        $response->assertStatus(502)
            ->assertJson(['error' => 'Transaction signing failed']);

        // C3: verify no zombie — status is FAILED, not CREATED
        $withdrawal = Withdrawal::first();
        $this->assertNotNull($withdrawal);
        $this->assertEquals(WithdrawalStatus::FAILED, $withdrawal->status);
        $this->assertNull($withdrawal->tx_hash);
        $this->assertNotNull($withdrawal->error_message);
    }

    /**
     * C3: Broadcast failure → withdrawal marked FAILED.
     */
    public function test_broadcast_failure_marks_withdrawal_failed(): void
    {
        $this->mockWallet(signResult: [
            'tx_hash' => '0x' . str_repeat('ab', 32),
            'signed_tx' => '0x' . str_repeat('cd', 100),
        ]);
        $this->mockRpcFactory(nonce: 0, broadcastThrows: new RpcException('broadcast failed'));

        $response = $this->postJson('/api/withdrawals', [
            'asset_gate' => 'eth_sepolia',
            'to_address' => '0x70997970C51812dc3A010C7d01b50e0d17dc79C8',
            'amount' => '0.001',
        ]);

        $response->assertStatus(502)
            ->assertJson(['error' => 'Transaction broadcast failed']);

        $withdrawal = Withdrawal::first();
        $this->assertEquals(WithdrawalStatus::FAILED, $withdrawal->status);
    }

    /**
     * H10: Amount too small (converts to 0 base units) → 422.
     */
    public function test_zero_base_units_rejected(): void
    {
        $this->mockWallet();
        $this->mockRpcFactory();

        // 0.0000000000000000001 ETH = 0.1 wei → truncates to 0
        $response = $this->postJson('/api/withdrawals', [
            'asset_gate' => 'eth_sepolia',
            'to_address' => '0x70997970C51812dc3A010C7d01b50e0d17dc79C8',
            'amount' => '0.0000000000000000001',
        ]);

        // Should fail at validation (precision check) or base units check
        $response->assertStatus(422);
    }

    /**
     * H1: RPC errors don't leak URL to client.
     */
    public function test_rpc_error_does_not_leak_url(): void
    {
        $this->mockWallet(signResult: [
            'tx_hash' => '0x' . str_repeat('ab', 32),
            'signed_tx' => '0x' . str_repeat('cd', 100),
        ]);
        $this->mockRpcFactory(nonce: 0, broadcastThrows: new RpcException('error at http://secret-rpc:8545'));

        $response = $this->postJson('/api/withdrawals', [
            'asset_gate' => 'eth_sepolia',
            'to_address' => '0x70997970C51812dc3A010C7d01b50e0d17dc79C8',
            'amount' => '0.001',
        ]);

        $response->assertStatus(502);
        // H1: response must NOT contain the RPC URL
        $this->assertStringNotContainsString('secret-rpc', $response->getContent());
        $this->assertStringNotContainsString('8545', $response->getContent());
    }

    /**
     * H9: ERC20 gate without token_contract → 500 (not crash).
     */
    public function test_erc20_without_token_contract_returns_500(): void
    {
        // Create a broken ERC20 gate with no contract
        $ethGate = Gate::where('name', 'eth_sepolia')->first();
        Gate::create([
            'name' => 'broken_erc20',
            'rpc_url' => 'http://127.0.0.1:8545',
            'chain_id' => 11155111,
            'confirmations_required' => 12,
            'parent_gate_id' => $ethGate->id,
            'asset_type' => 'ERC20',
            'token_contract' => null, // H9: missing!
            'token_decimals' => 6,
            'wallet_gate_name' => 'ethereum',
        ]);

        $this->mockWallet();
        $this->mockRpcFactory();

        $response = $this->postJson('/api/withdrawals', [
            'asset_gate' => 'broken_erc20',
            'to_address' => '0x70997970C51812dc3A010C7d01b50e0d17dc79C8',
            'amount' => '10',
        ]);

        $response->assertStatus(500)
            ->assertJson(['error' => 'Internal configuration error']);
    }

    // --- Helpers ---

    private function mockWallet(?array $signResult = null, ?\Throwable $signThrows = null): void
    {
        $mock = $this->mock(WalletClient::class);
        $mock->shouldReceive('validateAddress')->andReturn(true);
        $mock->shouldReceive('createAddress')->andReturn('0xf39Fd6e51aad88F6F4ce6aB8827279cffFb92266');

        if ($signThrows) {
            $mock->shouldReceive('signTx')->andThrow($signThrows);
        } elseif ($signResult) {
            $mock->shouldReceive('signTx')->andReturn($signResult);
        }
    }

    private function mockRpcFactory(int $nonce = 0, ?\Throwable $broadcastThrows = null): void
    {
        $mockRpc = \Mockery::mock(EthRpcClient::class);
        $mockRpc->shouldReceive('getTransactionCount')->andReturn($nonce);

        if ($broadcastThrows) {
            $mockRpc->shouldReceive('sendRawTransaction')->andThrow($broadcastThrows);
        } else {
            $mockRpc->shouldReceive('sendRawTransaction')->andReturn('0x' . str_repeat('ab', 32));
        }

        $mockFactory = $this->mock(EthRpcClientFactory::class);
        $mockFactory->shouldReceive('make')->andReturn($mockRpc);
    }
}
