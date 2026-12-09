<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->unsignedInteger('cod_penalty_fee')->default(0));
        Schema::table('users', fn (Blueprint $table) => $table->boolean('cod_penalty_pending')->default(false));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('cod_penalty_pending'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('cod_penalty_fee'));
    }
};
