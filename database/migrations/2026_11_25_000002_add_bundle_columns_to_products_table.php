<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('parent_product_id')->nullable()->after('pack_id')->constrained('products')->nullOnDelete();
            $table->json('required_parent_plans')->nullable()->after('parent_product_id');
            $table->string('exclusive_group', 50)->nullable()->after('required_parent_plans');
            $table->boolean('inherit_parent_variant')->default(false)->after('exclusive_group');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_product_id');
            $table->dropColumn(['required_parent_plans', 'exclusive_group', 'inherit_parent_variant']);
        });
    }
};
