<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('url_click_events', function (Blueprint $table) {
            $table->id();
            $table->string('short_code', 32)->index();
            $table->string('referrer', 255)->default('direct');
            $table->string('ip_hash', 16)->nullable();
            $table->timestamp('clicked_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('url_click_events');
    }
};
