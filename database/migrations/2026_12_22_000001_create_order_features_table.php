<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each order's final features, saved for searching the admin order list. A copy: the grants stay
 * the real data, and App\Services\OrderFeatures rebuilds these rows from them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_features', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('order_id'); // orders.id is an int
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('value')->nullable();        // the final value as stored text ('1'/'0', a number, null = unlimited)
            $table->unsignedBigInteger('number')->nullable(); // a number feature's count (null = unlimited)
            $table->boolean('has')->default(false);      // on / more than 0 / unlimited / a value
            $table->date('ends_at')->nullable();         // a date feature's last day (null = never)
            $table->timestamps();

            $table->unique(['order_id', 'code']);
            $table->index(['code', 'has']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_features');
    }
};
