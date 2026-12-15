<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engine_register', function (Blueprint $table): void {
            $table->id();
            $table->string('engine')->unique();
            $table->unsignedInteger('runtime')->nullable();
            $table->string('place');
            $table->string('area')->nullable();
            foreach (['region', 'city', 'address', 'operator'] as $field) {
                $table->string($field)->nullable();
            }
            $table->unsignedInteger('source_row')->nullable();
            $table->unsignedInteger('revision')->default(1);
        });
        Schema::table('divisions', function (Blueprint $table): void {
            $table->boolean('engine_register_entry')->default(false);
        });
        if (! config('dashboard.load_prototype_data')) {
            return;
        }

        $rows = json_decode(file_get_contents(database_path('seeders/engine-register.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($rows as &$row) {
            $row['area'] = match ($row['region']) {
                'Казахстан', 'Узбекистан', 'Туркменистан' => 'foreign',
                '', '—', null => null,
                default => 'russia',
            };
        }
        unset($row);
        DB::transaction(function () use ($rows): void {
            foreach (array_chunk($rows, 80) as $chunk) {
                DB::table('engine_register')->insert($chunk);
            }
        });
    }

    public function down(): void
    {
        Schema::table('divisions', function (Blueprint $table): void {
            $table->dropColumn('engine_register_entry');
        });
        Schema::dropIfExists('engine_register');
    }
};
