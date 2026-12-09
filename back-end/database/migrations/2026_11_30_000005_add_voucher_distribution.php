<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table): void {
            $table->boolean('is_public')->default(true);
        });
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->foreignId('voucher_id')->nullable()->constrained()->nullOnDelete();
        });
        Schema::create('saved_vouchers', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('voucher_id')->constrained()->cascadeOnDelete();
            $table->timestamp('saved_at');
            $table->primary(['user_id', 'voucher_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_vouchers');
        Schema::table('campaigns', fn (Blueprint $table) => $table->dropConstrainedForeignId('voucher_id'));
        Schema::table('vouchers', fn (Blueprint $table) => $table->dropColumn('is_public'));
    }
};
