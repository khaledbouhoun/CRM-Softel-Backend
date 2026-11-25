<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data-driven product configurator: a product owns plans (tiers), modules (core modules and add-ons) and
 * plan_module_rules that say which module is required / optional in which plan, at which level. The exact
 * selection of a prospect/customer is stored on prospect_products (plan_id + configuration JSON).
 * Existing rows stay valid: both new prospect_products columns are nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('name', 150);
            $table->json('name_i18n')->nullable();
            $table->text('description')->nullable();
            $table->json('description_i18n')->nullable();
            // none: no A/B variants; single: exactly one; multiple: any non-empty subset; all: every allowed variant together.
            $table->string('variant_mode', 20)->default('none');
            $table->json('allowed_variants')->nullable();
            $table->boolean('allow_addons')->default(true);
            $table->boolean('enforce_exclusive_groups')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['product_id', 'code']);
        });

        Schema::create('product_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('name', 150);
            $table->json('name_i18n')->nullable();
            $table->boolean('is_addon')->default(false);
            $table->json('supported_levels')->nullable();
            $table->json('supported_variants')->nullable();
            $table->string('exclusive_group', 50)->nullable();
            $table->boolean('inherit_plan_variant')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['product_id', 'code']);
        });

        Schema::create('plan_module_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('product_plans')->cascadeOnDelete();
            $table->foreignId('module_id')->constrained('product_modules')->cascadeOnDelete();
            $table->boolean('is_required')->default(false);
            $table->boolean('is_optional')->default(false);
            $table->json('allowed_levels')->nullable();
            $table->string('default_level', 30)->nullable();
            $table->timestamps();

            $table->unique(['plan_id', 'module_id']);
        });

        Schema::table('prospect_products', function (Blueprint $table) {
            $table->foreignId('plan_id')->nullable()->constrained('product_plans')->nullOnDelete();
            $table->json('configuration')->nullable();
        });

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

        Schema::table('prospect_products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
            $table->dropColumn('configuration');
        });

        Schema::dropIfExists('plan_module_rules');
        Schema::dropIfExists('product_modules');
        Schema::dropIfExists('product_plans');
    }
};
