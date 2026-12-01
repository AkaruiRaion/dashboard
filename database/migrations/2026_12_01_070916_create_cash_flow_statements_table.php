<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $statement = json_decode(file_get_contents(database_path('seeders/cash-flow-2026.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($statement['periods'] as &$period) {
            $period['inflow'] = $period['outflow'] = null;
            foreach ($period['accounts'] as &$account) {
                $account['amounts'] = [null, null, null];
            }
            unset($account);
        }
        unset($period);
        foreach ($statement['articles'] as &$article) {
            $article['values'] = array_fill(0, 12, null);
        }
        unset($article);
        Schema::create('cash_flow_statements', function (Blueprint $table): void {
            $table->unsignedSmallInteger('year')->primary();
            $table->json('periods');
            $table->json('articles');
            $table->uuid('revision')->nullable();
            $table->timestamps();
        });
        DB::table('cash_flow_statements')->insert([
            'year' => 2026,
            'periods' => json_encode($statement['periods'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'articles' => json_encode($statement['articles'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Schema::table('divisions', function (Blueprint $table): void {
            $table->boolean('cash_flow_import')->default(false);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_flow_statements');
        Schema::table('divisions', function (Blueprint $table): void {
            $table->dropColumn('cash_flow_import');
        });
    }
};
