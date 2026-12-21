<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Integration;

use Brick\DateTime\LocalDate;
use Brick\DateTime\LocalTime;
use ExplicitSql\Tests\Integration\Fixtures\JsonRow;
use ExplicitSql\Tests\Integration\Fixtures\ScalarRow;
use ExplicitSql\Tests\Integration\Fixtures\TimeJson;
use ExplicitSql\Tests\Integration\Fixtures\TimeRow;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 値の書き込みと読み込みの変換を、5つの DB で確かめる(requirements.md 4.2)。DB ごとに、ドライバが返す値の形が異なるため。
 */
final class TypesTest extends IntegrationTestCase
{
    /**
     * bool、大きな整数、浮動小数点数、DECIMAL を書き込み、読み込む。bool の値で検索できる。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testScalars(string $driver): void
    {
        $this->createTable($driver, 'scalars', match ($driver) {
            'pgsql' => 'id INT PRIMARY KEY, flag BOOLEAN NOT NULL, big BIGINT NOT NULL, ratio DOUBLE PRECISION NOT NULL, amount NUMERIC(20, 2) NOT NULL',
            'mysql', 'mariadb' => 'id INT PRIMARY KEY, flag BOOLEAN NOT NULL, big BIGINT NOT NULL, ratio DOUBLE NOT NULL, amount DECIMAL(20, 2) NOT NULL',
            'sqlsrv' => 'id INT PRIMARY KEY, flag BIT NOT NULL, big BIGINT NOT NULL, ratio FLOAT NOT NULL, amount DECIMAL(20, 2) NOT NULL',
            // SQLite の NUMERIC は、小数を REAL として保存するため、DECIMAL は文字列で持つ
            default => 'id INTEGER PRIMARY KEY, flag INTEGER NOT NULL, big INTEGER NOT NULL, ratio REAL NOT NULL, amount TEXT NOT NULL',
        });
        $sql = $this->executor($driver);
        $insert = 'INSERT INTO scalars (id, flag, big, ratio, amount) VALUES ({{ $id }}, {{ $flag }}, {{ $big }}, {{ $ratio }}, {{ $amount }})';
        $sql->execute($insert, ['id' => 1, 'flag' => true, 'big' => 9_000_000_000, 'ratio' => 1.25, 'amount' => new \BcMath\Number('123456789012345678.50')]);
        $sql->execute($insert, ['id' => 2, 'flag' => false, 'big' => -1, 'ratio' => -0.5, 'amount' => '-0.25']);

        $rows = $sql->fetchAll(ScalarRow::class, 'SELECT flag, big, ratio, amount, amount AS amount_number, amount AS amount_float FROM scalars ORDER BY id');
        self::assertTrue($rows[0]->flag);
        self::assertSame(9_000_000_000, $rows[0]->big);
        self::assertSame(1.25, $rows[0]->ratio);
        self::assertSame('123456789012345678.50', $rows[0]->amount);
        self::assertSame('123456789012345678.50', (string) $rows[0]->amountNumber);
        self::assertSame((float) '123456789012345678.50', $rows[0]->amountFloat);
        self::assertFalse($rows[1]->flag);
        self::assertSame(-1, $rows[1]->big);
        self::assertSame(-0.5, $rows[1]->ratio);
        // SQL Server のドライバは、1未満の DECIMAL の先頭の 0 を省く
        self::assertSame($driver === 'sqlsrv' ? '-.25' : '-0.25', $rows[1]->amount);
        self::assertSame('-0.25', (string) $rows[1]->amountNumber);

        self::assertSame([2], $sql->fetchColumn('int', 'SELECT id FROM scalars WHERE flag = {{ $flag }}', ['flag' => false]));
        self::assertTrue($sql->fetchValue('bool', 'SELECT flag FROM scalars WHERE id = 1'));
    }

    /**
     * 日時の型を書き込み、読み込む。小数秒は DB ごとの形で返るが、同じ値になる。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testDateTimes(string $driver): void
    {
        $this->createTimes($driver);

        $row = $this->executor($driver)->fetchOne(TimeRow::class, 'SELECT ts, ts AS ts_local, d, d AS d_time, t FROM times WHERE id = 1');
        self::assertNotNull($row);
        self::assertSame('2026-12-10 10:00:00.500000 +09:00', $row->ts->format('Y-m-d H:i:s.u P'));
        self::assertSame('2026-12-10T10:00:00.5', (string) $row->tsLocal);
        self::assertSame('2026-12-10', (string) $row->d);
        self::assertSame('2026-12-10 00:00:00 +09:00', $row->dTime->format('Y-m-d H:i:s P'));
        self::assertSame('10:00:00.25', (string) $row->t);

        $row = $this->executor($driver)->fetchOne(TimeRow::class, 'SELECT ts, ts AS ts_local, d, d AS d_time, t FROM times WHERE id = 2');
        self::assertNotNull($row);
        self::assertSame('2026-02-28 23:59:59.000000 +09:00', $row->ts->format('Y-m-d H:i:s.u P'));
        self::assertSame('00:00', (string) $row->t);
    }

    /**
     * オフセットを持つ型(PostgreSQL の timestamptz、SQL Server の datetimeoffset)は、アプリケーションのタイムゾーンに変換して読み込む。
     *
     * @param string $driver ドライバ名
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['pgsql'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['sqlsrv'])]
    public function testOffset(string $driver): void
    {
        $this->createTable($driver, 'zoned_times', 'id INT PRIMARY KEY, ts ' . ($driver === 'pgsql' ? 'TIMESTAMPTZ' : 'DATETIMEOFFSET(7)'));
        $sql = $this->executor($driver);
        $sql->execute("INSERT INTO zoned_times (id, ts) VALUES (1, {{ format(\$ts, 'Y-m-d H:i:s.uP') }})", ['ts' => new \DateTimeImmutable('2026-12-10 10:00:00.5', new \DateTimeZone('America/New_York'))]);

        self::assertSame('2026-12-11 00:00:00.500000 +09:00', self::dateTime($sql->fetchValue(\DateTimeImmutable::class, 'SELECT ts FROM zoned_times'))->format('Y-m-d H:i:s.u P'));
    }

    /**
     * SQL Server の datetime2 の7桁の小数秒は、日時のクラスでは7桁目を切り捨て、LocalDateTime では保持する。
     */
    public function testSevenDigitFraction(): void
    {
        $sql = $this->executor('sqlsrv');
        $value = "SELECT CAST('2026-12-10 10:00:00.1234567' AS DATETIME2(7))";

        self::assertSame('10:00:00.123456', self::dateTime($sql->fetchValue(\DateTimeImmutable::class, $value))->format('H:i:s.u'));
        self::assertSame('2026-12-10T10:00:00.1234567', (string) $sql->fetchValue(\Brick\DateTime\LocalDateTime::class, $value));
    }

    /**
     * DB の関数で組み立てた JSON の中の日時を、データクラスに読み込む。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testJsonFromDatabase(string $driver): void
    {
        $this->createTimes($driver);

        $row = $this->executor($driver)->fetchOne(JsonRow::class, match ($driver) {
            'pgsql' => <<<'SQL'
                SELECT
                    (SELECT json_build_object('id', id, 'ts', ts, 'ts_local', ts, 'd', d) FROM times WHERE id = 1) AS first,
                    (SELECT json_agg(json_build_object('id', id, 'ts', ts, 'ts_local', ts, 'd', d) ORDER BY id) FROM times) AS "all"
                SQL,
            'mysql', 'mariadb' => <<<'SQL'
                SELECT
                    (SELECT JSON_OBJECT('id', id, 'ts', ts, 'ts_local', ts, 'd', d) FROM times WHERE id = 1) AS first,
                    (SELECT JSON_ARRAYAGG(JSON_OBJECT('id', id, 'ts', ts, 'ts_local', ts, 'd', d)) FROM (SELECT * FROM times ORDER BY id) t) AS `all`
                SQL,
            'sqlsrv' => <<<'SQL'
                SELECT
                    (SELECT id, ts, ts AS ts_local, d FROM times WHERE id = 1 FOR JSON PATH, WITHOUT_ARRAY_WRAPPER) AS first,
                    (SELECT id, ts, ts AS ts_local, d FROM times ORDER BY id FOR JSON PATH) AS [all]
                SQL,
            default => <<<'SQL'
                SELECT
                    (SELECT json_object('id', id, 'ts', ts, 'ts_local', ts, 'd', d) FROM times WHERE id = 1) AS first,
                    (SELECT json_group_array(json_object('id', id, 'ts', ts, 'ts_local', ts, 'd', d)) FROM (SELECT * FROM times ORDER BY id)) AS "all"
                SQL,
        });

        self::assertNotNull($row);
        self::assertSame('2026-12-10 10:00:00.500000 +09:00', $row->first->ts->format('Y-m-d H:i:s.u P'));
        self::assertSame('2026-12-10T10:00:00.5', (string) $row->first->tsLocal);
        self::assertSame('2026-12-10', (string) $row->first->d);
        self::assertSame([1, 2], array_map(static fn(TimeJson $item): int => $item->id, $row->all));
        self::assertSame('2026-02-28 23:59:59', $row->all[1]->ts->format('Y-m-d H:i:s'));
    }

    /**
     * json() で書き込んだ JSON を、#[Json] array で読み込む。JSON の型の違い(jsonb はキーを並べ替える)によらず、同じ値になる。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testJsonRoundTrip(string $driver): void
    {
        $this->createTable(
            $driver,
            'documents',
            'id INT PRIMARY KEY, body ' . match ($driver) {
                'pgsql' => 'JSONB',
                'mysql', 'mariadb' => 'JSON',
                'sqlsrv' => 'NVARCHAR(MAX)',
                default => 'TEXT',
            },
        );
        $sql = $this->executor($driver);
        $body = ['name' => '日本語', 'tags' => ['a', 'b'], 'count' => 2, 'big' => PHP_INT_MAX, 'none' => null];
        $sql->execute('INSERT INTO documents (id, body) VALUES (1, {{ json($body) }})', ['body' => $body]);

        $row = $sql->fetchOne(\ExplicitSql\Tests\Integration\Fixtures\DocumentRow::class, 'SELECT body FROM documents');
        self::assertNotNull($row);
        $read = $row->body;
        ksort($read);
        ksort($body);
        self::assertSame($body, $read);
    }

    /**
     * PostgreSQL の jsonb の演算子 `?` は、テンプレートでは `??` と書く。
     */
    public function testJsonbQuestionMark(): void
    {
        $sql = $this->executor('pgsql');

        self::assertTrue($sql->fetchValue('bool', 'SELECT CAST({{ json($doc) }} AS jsonb) ?? {{ $key }}', ['doc' => ['a' => 1], 'key' => 'a']));
        self::assertFalse($sql->fetchValue('bool', "SELECT CAST({{ json(\$doc) }} AS jsonb) ??| ARRAY['b', 'c']", ['doc' => ['a' => 1]]));
    }

    /**
     * 値が日時のオブジェクトであることを確かめて返す。
     *
     * @param mixed $value fetchValue の結果
     *
     * @return \DateTimeImmutable 日時
     */
    private static function dateTime(mixed $value): \DateTimeImmutable
    {
        self::assertInstanceOf(\DateTimeImmutable::class, $value);

        return $value;
    }

    /**
     * times テーブルを作り、2行を入れる。
     *
     * 1行目は小数秒を持ち、書式を指定して書き込む(既定の書式は小数秒を付けないため)。2行目は小数秒を持たず、既定の書式で書き込む。
     *
     * @param string $driver ドライバ名
     */
    private function createTimes(string $driver): void
    {
        $this->createTable($driver, 'times', match ($driver) {
            'pgsql' => 'id INT PRIMARY KEY, ts TIMESTAMP(6) NOT NULL, d DATE NOT NULL, t TIME(6) NOT NULL',
            'mysql', 'mariadb' => 'id INT PRIMARY KEY, ts DATETIME(6) NOT NULL, d DATE NOT NULL, t TIME(6) NOT NULL',
            'sqlsrv' => 'id INT PRIMARY KEY, ts DATETIME2(7) NOT NULL, d DATE NOT NULL, t TIME(7) NOT NULL',
            default => 'id INTEGER PRIMARY KEY, ts TEXT NOT NULL, d TEXT NOT NULL, t TEXT NOT NULL',
        });
        $sql = $this->executor($driver);
        $timezone = new \DateTimeZone(self::TIMEZONE);
        $sql->execute("INSERT INTO times (id, ts, d, t) VALUES (1, {{ format(\$ts, 'Y-m-d H:i:s.u') }}, {{ \$d }}, {{ format(\$t, 'H:i:s.u') }})", [
            'ts' => new \DateTimeImmutable('2026-12-10 10:00:00.5', $timezone),
            'd' => LocalDate::of(2026, 12, 10),
            't' => LocalTime::of(10, 0, 0, 250_000_000),
        ]);
        $sql->execute('INSERT INTO times (id, ts, d, t) VALUES (2, {{ $ts }}, {{ $d }}, {{ $t }})', [
            'ts' => new \DateTimeImmutable('2026-02-28 23:59:59', $timezone),
            'd' => LocalDate::of(2026, 2, 28),
            't' => LocalTime::midnight(),
        ]);
    }
}
