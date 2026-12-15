<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Division;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ReleaseReferenceSeeder extends Seeder
{
    public function run(): void
    {
        $names = [
            'УТК', 'ОПиМ', 'Служба директора по экономике и финансам', 'Производство ГПА', 'ПДО',
            'Цех 18', 'Цех 10', 'Цех 5', 'Цех 17', 'Цех 11', 'Цех 6', 'Цех 2', 'Цех 9', 'Цех 1',
            'Уч. 4', 'ИЦ', 'Гл. технолог', 'Гл. металлург', 'Цех 137', 'Гл. механик',
            'Гл. инженер - гл. конструктор', 'Директор по закупкам', 'ОТиПБ',
        ];

        DB::transaction(function () use ($names): void {
            foreach ($names as $name) {
                Division::firstOrCreate(['name' => $name]);
            }
        });
    }
}
