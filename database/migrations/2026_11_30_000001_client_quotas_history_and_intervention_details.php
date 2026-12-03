<?php

use App\Models\InterventionType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - Client quotas (workstations / dossiers) live on the customer and are only changed by staff;
 *   customers no longer state them on renewal quote requests.
 * - customer_events: persistent per-client history register (timeline).
 * - Intervention types aligned with the team's workflow (+ description), reusable consultation details
 *   (intervention_details) and a free consultation note on interventions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospects', function (Blueprint $table) {
            $table->unsignedInteger('workstations_count')->default(0);
            $table->unsignedInteger('dossiers_count')->default(0);
        });

        if (Schema::hasColumn('renewal_requests', 'workstations_count')) {
            Schema::table('renewal_requests', fn (Blueprint $table) => $table->dropColumn(['workstations_count', 'dossiers_count']));
        }

        Schema::create('customer_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prospect_id')->constrained('prospects')->cascadeOnDelete();
            $table->string('category', 30);
            $table->string('event_type', 50);
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->json('metadata')->nullable();
            $table->string('actor_name', 100)->nullable();
            $table->string('related_type', 50)->nullable();
            $table->unsignedBigInteger('related_id')->nullable();
            $table->dateTime('occurred_at');
            $table->timestamps();
            $table->index(['prospect_id', 'occurred_at']);
            $table->index(['prospect_id', 'category']);
        });

        Schema::table('intervention_types', function (Blueprint $table) {
            if (! Schema::hasColumn('intervention_types', 'description')) {
                $table->text('description')->nullable()->after('name');
            }
        });

        Schema::create('intervention_details', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->foreignId('intervention_type_id')->nullable()->constrained('intervention_types')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['name', 'intervention_type_id']);
        });

        Schema::table('interventions', function (Blueprint $table) {
            $table->text('consultation_note')->nullable();
        });

        Schema::create('intervention_intervention_detail', function (Blueprint $table) {
            $table->id();
            $table->foreignId('intervention_id')->constrained('interventions')->cascadeOnDelete();
            $table->foreignId('intervention_detail_id')->constrained('intervention_details')->cascadeOnDelete();
            $table->unique(['intervention_id', 'intervention_detail_id'], 'intervention_detail_pair_unique');
        });

        $this->syncInterventionTypes();
        $this->seedDetails();
    }

    /** Upserts the official types by code; legacy types are only deactivated (interventions may reference them). */
    private function syncInterventionTypes(): void
    {
        $now = now();
        foreach (InterventionType::DEFAULTS as $i => [$code, $name, $source, $color, $description]) {
            $values = ['name' => $name, 'description' => $description, 'source' => $source, 'color' => $color, 'sort_order' => $i + 1, 'is_active' => true, 'updated_at' => $now];
            if (DB::table('intervention_types')->where('code', $code)->exists()) {
                DB::table('intervention_types')->where('code', $code)->update($values);
            } else {
                DB::table('intervention_types')->insert($values + ['code' => $code, 'created_at' => $now]);
            }
        }

        DB::table('intervention_types')->whereIn('code', InterventionType::LEGACY_CODES)->update(['is_active' => false, 'updated_at' => $now]);
    }

    private function seedDetails(): void
    {
        $now = now();
        foreach (\App\Models\InterventionDetail::DEFAULTS as $i => $name) {
            if (! DB::table('intervention_details')->where('name', $name)->whereNull('intervention_type_id')->exists()) {
                DB::table('intervention_details')->insert(['name' => $name, 'is_active' => true, 'sort_order' => $i + 1, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intervention_intervention_detail');
        Schema::table('interventions', fn (Blueprint $table) => $table->dropColumn('consultation_note'));
        Schema::dropIfExists('intervention_details');
        Schema::table('intervention_types', fn (Blueprint $table) => $table->dropColumn('description'));
        Schema::dropIfExists('customer_events');

        Schema::table('renewal_requests', function (Blueprint $table) {
            $table->unsignedSmallInteger('workstations_count')->default(1)->after('years');
            $table->unsignedSmallInteger('dossiers_count')->default(1)->after('workstations_count');
        });
        Schema::table('prospects', fn (Blueprint $table) => $table->dropColumn(['workstations_count', 'dossiers_count']));
    }
};
