<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('historical_sales', function (Blueprint $table) {
            $table->id();
            $table->date('sold_on')->index();
            $table->string('product', 100);
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('amount_cents');
            $table->unsignedInteger('source_row');
            $table->char('fingerprint', 64)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('historical_sales');
    }
};
