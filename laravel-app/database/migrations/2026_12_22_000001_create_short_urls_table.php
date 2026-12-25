<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('short_urls', function (Blueprint $table) {
            $table->string('short_code', 32)->primary();
            $table->text('long_url');
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->boolean('is_custom')->default(false);
            $table->boolean('is_blocked')->default(false);
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('short_urls');
    }
};
