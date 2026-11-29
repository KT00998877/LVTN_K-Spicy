<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->text('manager_reply')->nullable();
            $table->timestamp('manager_replied_at')->nullable();
            $table->foreignId('manager_replied_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropConstrainedForeignId('manager_replied_by');
            $table->dropColumn(['manager_reply', 'manager_replied_at']);
        });
    }
};
