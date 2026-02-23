<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_gate_id')->constrained('gates');
            $table->foreignId('address_id')->constrained('addresses');
            $table->string('tx_hash', 66); // 0x + 64 hex chars
            $table->unsignedInteger('log_index')->default(0);
            $table->string('amount_base_units'); // stored as string, no float
            $table->unsignedBigInteger('block_number');
            $table->string('block_hash', 66);
            $table->string('from_address', 42)->nullable();
            $table->string('status')->default('CONFIRMED'); // CONFIRMED for indexed past confirmations
            $table->timestamps();

            $table->unique(['asset_gate_id', 'tx_hash', 'log_index']);
            $table->index('tx_hash');
            $table->index('block_number');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposits');
    }
};
