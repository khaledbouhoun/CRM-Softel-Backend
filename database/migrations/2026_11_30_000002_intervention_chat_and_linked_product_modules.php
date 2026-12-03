<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only: per-intervention customer chat switch (employee interventions) and
 * hybrid products (a standalone product such as Paye linked as an add-on module of another product).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('interventions', 'allow_customer_chat')) {
            Schema::table('interventions', function (Blueprint $table) {
                $table->boolean('allow_customer_chat')->default(false)->after('is_published');
            });
        }

        if (! Schema::hasColumn('product_modules', 'linked_product_id')) {
            Schema::table('product_modules', function (Blueprint $table) {
                $table->foreignId('linked_product_id')->nullable()->after('product_id')->constrained('products')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_modules', 'linked_product_id')) {
            Schema::table('product_modules', function (Blueprint $table) {
                $table->dropConstrainedForeignId('linked_product_id');
            });
        }
        if (Schema::hasColumn('interventions', 'allow_customer_chat')) {
            Schema::table('interventions', function (Blueprint $table) {
                $table->dropColumn('allow_customer_chat');
            });
        }
    }
};
