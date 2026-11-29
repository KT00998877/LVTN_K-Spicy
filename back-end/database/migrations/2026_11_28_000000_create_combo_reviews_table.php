<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('combo_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('suggestion_id')->constrained('menu_item_suggestions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->timestamps();
            $table->unique(['suggestion_id', 'user_id']);
            $table->index(['suggestion_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('combo_reviews');
    }
};
