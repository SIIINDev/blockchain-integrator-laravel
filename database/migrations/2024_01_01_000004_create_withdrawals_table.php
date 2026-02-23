<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('withdrawals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_gate_id')->constrained('gates');
            $table->string('to_address', 42);
            $table->string('amount');           // original amount as string ("0.0004", "100")
            $table->string('amount_base_units'); // converted via bcmath
            $table->string('status')->default('CREATED'); // CREATED | BROADCASTED
            $table->string('tx_hash', 66)->nullable();
            $table->text('signed_tx')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('withdrawals');
    }
};
