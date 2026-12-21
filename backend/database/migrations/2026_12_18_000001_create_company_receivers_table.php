<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SPEC 41: catalog of people who receive deliveries, per company. received_by_name on
 * deliveries stays a copy of the name, so deleting a receiver never changes saved deliveries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_receivers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 255);
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE company_receivers
            ADD CONSTRAINT company_receivers_name_not_blank CHECK (length(btrim(name)) > 0)
        SQL);
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX company_receivers_company_normalized_name_unique
            ON company_receivers (company_id, LOWER(BTRIM(name)))
        SQL);
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX company_receivers_one_default_per_company
            ON company_receivers (company_id) WHERE is_default
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('company_receivers');
    }
};
