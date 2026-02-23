<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C4: Add block_number/block_hash to withdrawals (parity with deposits).
 * C3: Add error_message for failed withdrawal audit trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withdrawals', function (Blueprint $table) {
            $table->unsignedBigInteger('block_number')->nullable()->after('signed_tx');
            $table->string('block_hash', 66)->nullable()->after('block_number');
            $table->string('error_message')->nullable()->after('block_hash');
        });
    }

    public function down(): void
    {
        Schema::table('withdrawals', function (Blueprint $table) {
            $table->dropColumn(['block_number', 'block_hash', 'error_message']);
        });
    }
};
