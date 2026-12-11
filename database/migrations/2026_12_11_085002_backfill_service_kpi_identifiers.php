<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $catalog = $this->catalog();
        $encode = static fn (array $data): string => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($catalog, $encode): void {
            $updates = [];
            $registers = DB::table('service_kpi_registers');
            foreach ((clone $registers)->orderBy('year')->lockForUpdate()->get() as $register) {
                $updates[$register->year] = [
                    'services' => $encode($this->identify(
                        json_decode($register->services, true, flags: JSON_THROW_ON_ERROR),
                        $catalog,
                        "год {$register->year}, основная книга",
                    )),
                ];
                if ($register->additional_workbooks !== null) {
                    $books = json_decode($register->additional_workbooks, true, flags: JSON_THROW_ON_ERROR);
                    foreach ($books as $index => &$book) {
                        $book['services'] = $this->identify($book['services'], $catalog, "год {$register->year}, дополнительная книга №".($index + 1));
                    }
                    unset($book);
                    $updates[$register->year]['additional_workbooks'] = $encode($books);
                }
            }

            foreach ($catalog as $group) {
                $groupId = DB::table('service_kpi_groups')->insertGetId(['code' => $group['code'], 'name' => $group['name']]);
                $indicatorIds = [];
                foreach ($group['indicators'] as $number => $indicator) {
                    $indicatorIds[$number] = DB::table('service_kpi_indicators')->insertGetId([
                        'group_id' => $groupId, 'code' => $indicator['code'], 'name' => $indicator['name'],
                    ]);
                }
                foreach ($group['parents'] as $number => $parent) {
                    DB::table('service_kpi_indicators')->where('id', $indicatorIds[$number])
                        ->update(['parent_id' => $indicatorIds[$parent]]);
                }
            }
            foreach ($updates as $year => $data) {
                (clone $registers)->where('year', $year)->update($data);
            }
        }, 3);
    }

    public function down(): void
    {
        throw new LogicException('Постоянные коды KPI сохраняются при откате приложения. Для отката данных используйте проверенную резервную копию.');
    }

    private function catalog(): array
    {
        $archive = json_decode(file_get_contents(database_path('seeders/service-kpi-2026.json')), true, flags: JSON_THROW_ON_ERROR);
        $mapping = json_decode(file_get_contents(database_path('seeders/service-kpi-identifiers-2026.json')), true, flags: JSON_THROW_ON_ERROR);
        $catalog = $groupCodes = $indicatorCodes = [];
        foreach ($archive['services'] as $group) {
            $id = $group['id'];
            $approved = $mapping[$id] ?? [];
            $code = $approved['code'] ?? '';
            $this->checkCode($code, $groupCodes, "группа $id");
            $indicators = [];
            foreach ($group['rows'] as $row) {
                $number = $row['number'];
                $indicatorCode = $approved['indicators'][$number] ?? '';
                $this->checkCode($indicatorCode, $indicatorCodes, "группа $id, номер $number");
                $indicators[$number] = ['name' => $row['name'], 'code' => $indicatorCode];
            }
            if (count($indicators) !== count($group['rows']) || count($indicators) !== count($approved['indicators'] ?? [])) {
                throw new RuntimeException("Таблица KPI: состав номеров в группе $id не совпадает с эталоном.");
            }
            $parents = $approved['parents'] ?? [];
            foreach ($parents as $number => $parent) {
                if (! isset($indicators[$number], $indicators[$parent]) || isset($parents[$parent])) {
                    throw new RuntimeException("Таблица KPI: неверный родитель показателя $id/$number.");
                }
            }
            $catalog[$id] = ['code' => $code, 'name' => $group['name'], 'indicators' => $indicators, 'parents' => $parents];
        }
        if (count($catalog) !== 57 || count($mapping) !== 57 || count($indicatorCodes) !== 167) {
            throw new RuntimeException('Таблица KPI должна однозначно покрывать 57 групп и 167 показателей.');
        }

        return $catalog;
    }

    private function checkCode(string $code, array &$seen, string $context): void
    {
        $key = strtolower($code);
        if (! preg_match('/\A[A-Za-z0-9_]{1,80}\z/', $code) || isset($seen[$key])) {
            throw new RuntimeException("Таблица KPI: отсутствует, недопустим или повторяется код ($context).");
        }
        $seen[$key] = true;
    }

    private function identify(array $groups, array $catalog, string $context): array
    {
        $seen = [];
        foreach ($groups as &$group) {
            $id = $group['id'];
            $expected = $catalog[$id] ?? null;
            if ($expected === null || $group['name'] !== $expected['name'] || isset($seen[$id])
                || ($group['group_code'] ?? $expected['code']) !== $expected['code']) {
                throw new RuntimeException("Переход KPI остановлен ($context): нет однозначного соответствия группы $id.");
            }
            $seen[$id] = true;
            $group['group_code'] = $expected['code'];
            $numbers = [];
            foreach ($group['rows'] as &$row) {
                $number = $row['number'];
                $indicator = $expected['indicators'][$number] ?? null;
                if ($indicator === null || $row['name'] !== $indicator['name'] || isset($numbers[$number])
                    || ($row['indicator_code'] ?? $indicator['code']) !== $indicator['code']) {
                    throw new RuntimeException("Переход KPI остановлен ($context): нет однозначного соответствия показателя $id/$number.");
                }
                $numbers[$number] = true;
                $row['indicator_code'] = $indicator['code'];
            }
            unset($row);
        }
        unset($group);

        return $groups;
    }
};
