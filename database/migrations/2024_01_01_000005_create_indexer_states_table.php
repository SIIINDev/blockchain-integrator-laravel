<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('indexer_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('base_gate_id')->unique()->constrained('gates');
            $table->unsignedBigInteger('last_scanned_block')->default(0);
            $table->string('last_block_hash', 66)->nullable(); // for parent_hash verification
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('indexer_states');
    }
};
