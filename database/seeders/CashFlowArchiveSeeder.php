<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CashFlowArchiveSeeder extends Seeder
{
    public function run(): void
    {
        $statement = json_decode(file_get_contents(database_path('seeders/cash-flow-2026.json')), true, flags: JSON_THROW_ON_ERROR);
        DB::table('cash_flow_statements')->where('year', 2026)->whereNull('revision')->update([
            'periods' => json_encode($statement['periods'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'articles' => json_encode($statement['articles'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'revision' => (string) Str::uuid(), 'updated_at' => now(),
        ]);
    }
}
