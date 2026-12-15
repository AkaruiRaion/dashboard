<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Services\DataEntry\QualityPositionRegister;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

class QualityMssqlSource
{
    private const array COLUMNS = ['CEX', 'OBOZN', 'NAIM', 'NDOK', 'DATAD', 'CEXV', 'KOL', 'KODOTKL', 'PRICH_OTKL', 'OPOBN'];

    private const array KEY_FIELDS = ['act_date', 'act_number', 'unit', 'part', 'culprit', 'deviation_code', 'operation'];

    public static function contentHash(array $row): string
    {
        return hash('sha256', json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** @return array<string,array{act_date: string, act_number: string, unit: string, culprit: ?string, part: string, part_name: ?string, product: null, quantity: ?int, deviation_code: ?string, cause: ?string, operation: ?string}> */
    public function fetch(string $from, string $to, int &$received): array
    {
        $rows = [];
        $received = 0;
        $complete = false;
        $hasData = false;
        $limit = max(1, min(20000, config('import_sources.quality_mssql.max_rows')));

        try {
            $statement = $this->statement($from, $to);
            do {
                if ($statement->columnCount() === 0) {
                    continue;
                }
                $columns = [];
                for ($index = 0; $index < $statement->columnCount(); $index++) {
                    $columns[] = strtoupper($statement->getColumnMeta($index)['name'] ?? '');
                }
                if ($columns === ['QUALITY_SYNC_RETURN_CODE'] && $hasData && ! $complete) {
                    $code = $statement->fetchColumn();
                    if (! in_array($code, [0, '0'], true) || $statement->fetchColumn() !== false) {
                        throw new RuntimeException('P_GETBRAK вернула ошибку или неполный результат.');
                    }
                    $complete = true;

                    continue;
                }
                if ($hasData || count($columns) !== count(array_unique($columns))
                    || array_diff(self::COLUMNS, $columns) || array_diff($columns, [...self::COLUMNS, 'DATAD_STR', 'ID'])) {
                    throw $this->invalid('P_GETBRAK вернула неожиданный набор столбцов.');
                }
                $hasData = true;
                while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                    if (++$received > $limit) {
                        throw $this->invalid("Превышен лимит выгрузки MSSQL ($limit позиций).", $received);
                    }
                    $data = $this->normalize(array_change_key_case($row, CASE_UPPER), $from, $to, $received);
                    $keyParts = array_map(fn (string $field): int|string|null => $data[$field], self::KEY_FIELDS);
                    $key = QualityPositionRegister::MSSQL_SOURCE_PREFIX.self::contentHash($keyParts);
                    if (isset($rows[$key])) {
                        throw $this->invalid('В выгрузке повторяется составной ключ позиции. Уточните группировку P_GETBRAK.', $received);
                    }
                    $rows[$key] = $data;
                }
            } while ($statement->nextRowset());
        } catch (PDOException $error) {
            $state = (string) ($error->errorInfo[0] ?? $error->getCode());
            $suffix = preg_match('/\A[A-Z0-9]{5}\z/', $state) ? " (SQLSTATE $state)" : '';

            throw new RuntimeException("Ошибка подключения к MSSQL или чтения P_GETBRAK$suffix.");
        } finally {
            DB::purge('quality_mssql');
        }

        if (! $complete) {
            throw new RuntimeException('MSSQL не подтвердила завершение P_GETBRAK.');
        }

        ksort($rows, SORT_STRING);

        return $rows;
    }

    protected function statement(string $from, string $to): PDOStatement
    {
        if (! in_array('sqlsrv', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('На воркере отсутствует драйвер PDO_SQLSRV.');
        }
        $config = config('database.connections.quality_mssql');
        if (blank($config['host']) || blank($config['database']) || blank($config['username']) || blank($config['password'])
            || $config['port'] < 1 || $config['port'] > 65535
            || ! in_array(strtolower($config['encrypt']), ['yes', 'no', 'strict'], true)
            || $config['login_timeout'] < 1 || $config['login_timeout'] > 20
            || $config['query_timeout'] < 1 || $config['query_timeout'] > 60) {
            throw new RuntimeException('Проверьте реквизиты подключения и таймауты MSSQL в окружении.');
        }

        $statement = DB::connection('quality_mssql')->getPdo()->prepare(
            'DECLARE @result int;
             EXEC @result = [dbo].[P_GETBRAK] @DATAD_FROM = ?, @DATAD_TO = ?;
             SELECT @result AS quality_sync_return_code;',
            [
                PDO::SQLSRV_ATTR_QUERY_TIMEOUT => $config['query_timeout'],
                PDO::SQLSRV_ATTR_FORMAT_DECIMALS => true,
            ],
        );
        $statement->execute([$from, $to]);

        return $statement;
    }

    private function normalize(array $row, string $from, string $to, int $number): array
    {
        $date = $row['DATAD'];
        if (! is_string($date) || ! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) || $date < $from || $date > $to) {
            throw $this->invalid('Некорректная DATAD или дата вне периода.', $number);
        }

        return [
            'act_date' => $date,
            'act_number' => $this->integer($row['NDOK'], 'NDOK', $number),
            'unit' => $this->integer($row['CEX'], 'CEX', $number),
            'culprit' => $this->integer($row['CEXV'], 'CEXV', $number, nullable: true),
            'part' => $this->string($row['OBOZN'], 'OBOZN', 25, $number, nullable: false),
            'part_name' => $this->string($row['NAIM'], 'NAIM', 25, $number),
            'product' => null,
            'quantity' => $this->quantity($row['KOL'], $number),
            'deviation_code' => $this->string($row['KODOTKL'], 'KODOTKL', 2, $number),
            'cause' => $this->string($row['PRICH_OTKL'], 'PRICH_OTKL', 90, $number),
            'operation' => $this->integer($row['OPOBN'], 'OPOBN', $number, nullable: true),
        ];
    }

    private function integer(mixed $value, string $column, int $row, bool $nullable = false): ?string
    {
        if ($value === null && $nullable) {
            return null;
        }
        if ((! is_int($value) && ! is_string($value))
            || ($int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => -2147483648, 'max_range' => 2147483647]])) === false) {
            throw $this->invalid("Ожидалось целое число в $column.", $row);
        }

        return (string) $int;
    }

    private function string(mixed $value, string $column, int $max, int $row, bool $nullable = true): ?string
    {
        if ($value === null && $nullable) {
            return null;
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max || str_contains($value, "\0")
            || (! $nullable && trim($value) === '')) {
            throw $this->invalid("Некорректная строка в $column.", $row);
        }

        return trim($value);
    }

    private function quantity(mixed $value, int $row): ?int
    {
        if ($value === null) {
            return null;
        }
        if ((! is_string($value) && ! is_int($value)) || ! preg_match('/\A([0-9]{1,35})(?:\.0{1,3})?\z/', (string) $value, $parts)
            || strlen($whole = ltrim($parts[1], '0')) > 10 || (int) $whole > QualityPositionRegister::MAX_QUANTITY) {
            throw $this->invalid('KOL должно быть целым числом от 0 до 1 000 000 000. Проверьте дробь, знак или превышение предела.', $row);
        }

        return (int) $whole;
    }

    private function invalid(string $message, ?int $row = null): RegisterImportValidationException
    {
        return RegisterImportValidationException::at(['mssql' => $message], ['row_number' => $row]);
    }
}
