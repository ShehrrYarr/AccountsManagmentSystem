<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Goods bought for departments, grouped: a head (e.g. "Wheat products") holds items (Atta, Maida,
 * Suji), and each item is counted in one unit (KG) from the units list. A goods payment may name
 * a head, and optionally one of its items.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('goods_heads', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('goods_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_head_id')->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['goods_head_id', 'name']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('goods_head_id')->nullable()->after('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('goods_item_id')->nullable()->after('goods_head_id')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('goods_item_id');
            $table->dropConstrainedForeignId('goods_head_id');
        });
        Schema::dropIfExists('goods_items');
        Schema::dropIfExists('goods_heads');
        Schema::dropIfExists('units');
    }
};
