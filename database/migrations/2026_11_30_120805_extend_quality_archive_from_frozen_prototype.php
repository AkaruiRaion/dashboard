<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private function archive(): array
    {
        return json_decode(file_get_contents(database_path('seeders/quality-acts-2026-11.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function up(): void
    {
        if (! config('dashboard.load_prototype_data')) {
            return;
        }

        $rows = $this->archive();
        if (count($rows) !== 9 || count(array_unique(array_column($rows, 'source_key'))) !== 9 || array_sum(array_column($rows, 'quantity')) !== 9) {
            throw new RuntimeException('Состав ноябрьского архива качества расходится с утверждённым макетом.');
        }
        DB::table('quality_act_records')->insert($rows);
    }

    public function down(): void
    {
        if (! config('dashboard.load_prototype_data')) {
            return;
        }

        DB::table('quality_act_records')->whereIn('source_key', array_column($this->archive(), 'source_key'))->delete();
    }
};
