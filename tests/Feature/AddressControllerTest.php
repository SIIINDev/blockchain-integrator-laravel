<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Gate;
use App\Services\WalletClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AddressControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\GateSeeder::class);
    }

    public function test_successful_address_creation(): void
    {
        $mock = $this->mock(WalletClient::class);
        $mock->shouldReceive('createAddress')
            ->with('ethereum', 0, 0, 15)
            ->once()
            ->andReturn('0x1234567890abcdef1234567890abcdef12345678');

        $response = $this->postJson('/api/addresses', [
            'base_gate' => 'eth_sepolia',
            'account' => 0,
            'change' => 0,
            'address_index' => 15,
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure(['id', 'gate', 'account', 'change', 'address_index', 'address'])
            ->assertJson([
                'gate' => 'eth_sepolia',
                'account' => 0,
                'change' => 0,
                'address_index' => 15,
                'address' => '0x1234567890abcdef1234567890abcdef12345678',
            ]);

        $this->assertDatabaseHas('addresses', [
            'address' => '0x1234567890abcdef1234567890abcdef12345678',
            'account' => 0,
            'change' => 0,
            'address_index' => 15,
        ]);
    }

    public function test_duplicate_address_returns_existing(): void
    {
        $gate = Gate::where('name', 'eth_sepolia')->first();

        $existing = Address::create([
            'gate_id' => $gate->id,
            'account' => 0,
            'change' => 0,
            'address_index' => 5,
            'address' => '0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        ]);

        // WalletClient should NOT be called for existing address
        $mock = $this->mock(WalletClient::class);
        $mock->shouldNotReceive('createAddress');

        $response = $this->postJson('/api/addresses', [
            'base_gate' => 'eth_sepolia',
            'account' => 0,
            'change' => 0,
            'address_index' => 5,
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'id' => $existing->id,
                'address' => '0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            ]);
    }

    public function test_erc20_gate_rejected(): void
    {
        $response = $this->postJson('/api/addresses', [
            'base_gate' => 'usdc_sepolia',
            'account' => 0,
            'change' => 0,
            'address_index' => 0,
        ]);

        $response->assertStatus(422)
            ->assertJson(['error' => 'Addresses can only be created for BASE (NATIVE) gates']);
    }

    public function test_unknown_gate_rejected(): void
    {
        $response = $this->postJson('/api/addresses', [
            'base_gate' => 'nonexistent_gate',
            'account' => 0,
            'change' => 0,
            'address_index' => 0,
        ]);

        $response->assertStatus(422);
    }

    public function test_missing_fields_rejected(): void
    {
        $response = $this->postJson('/api/addresses', []);

        $response->assertStatus(422);
    }

    public function test_wallet_service_unavailable_returns_502(): void
    {
        $mock = $this->mock(WalletClient::class);
        $mock->shouldReceive('createAddress')
            ->andThrow(new \App\Exceptions\WalletServiceException('Connection refused'));

        $response = $this->postJson('/api/addresses', [
            'base_gate' => 'eth_sepolia',
            'account' => 0,
            'change' => 0,
            'address_index' => 99,
        ]);

        $response->assertStatus(502)
            ->assertJson(['error' => 'Wallet service temporarily unavailable']);
    }
}
