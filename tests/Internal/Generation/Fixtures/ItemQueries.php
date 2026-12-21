<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation\Fixtures;

use ExplicitSql\Attributes;
use ExplicitSql\Tests\Fixtures\ItemRow;

/**
 * 自動実装の DAO(抽象クラスで宣言したもの)。実行の種類ごとのメソッド、部品、既定値、手書きのメソッドを持つ。
 */
#[Attributes\AutoImplement]
abstract class ItemQueries extends \ExplicitSql\Dao
{
    /** 取得する行の数の既定値 */
    protected const int LIMIT = 10;

    // @mago-expect lint:missing-docs
    /** 名前の条件 */
    #[Attributes\Fragment]
    protected const string NAME_IS = <<<'SQL'
        {{ identifier($alias) }}.name = {{ $name }}
        SQL;

    // @mago-expect lint:missing-docs
    /** 変換クラスで変換した名前(依存するファイルの収集で、cast() の変換クラスをたどることを確かめる) */
    #[Attributes\Fragment]
    protected const string UPPER_NAME = '{{ cast($name, \ExplicitSql\Tests\Internal\Types\Fixtures\UpperCaster::class) }}';

    /**
     * ID で行を取得する(読み込み用の接続)。
     *
     * @param int $id ID
     *
     * @return ?ItemRow 行。なければ null
     */
    #[Attributes\FetchOne(ItemRow::class, <<<'SQL'
        SELECT id, name FROM items WHERE id = {{ $id }}
        SQL)]
    abstract public function find(int $id): ?ItemRow;

    /**
     * ID で行を取得する(書き込み用の接続)。
     *
     * @param int $id ID
     *
     * @return ?ItemRow 行。なければ null
     */
    #[Attributes\FetchOneForWrite(ItemRow::class, <<<'SQL'
        SELECT id, name FROM items WHERE id = {{ $id }}
        SQL)]
    abstract public function findForWrite(int $id): ?ItemRow;

    /**
     * 名前で絞り込んだ行を取得する。名前が null なら絞り込まない。
     *
     * @param ?string $name 名前
     * @param int $limit 取得する行の数
     *
     * @return list<ItemRow> 行
     */
    #[Attributes\FetchAll(ItemRow::class, <<<'SQL'
        SELECT i.id, i.name FROM items i
        {% if $name !== null %}
            WHERE {% include NAME_IS(alias: 'i', name: $name) %}
        {% endif %}
        ORDER BY i.id LIMIT {{ $limit }}
        SQL)]
    abstract public function search(?string $name = null, int $limit = self::LIMIT): array;

    /**
     * ID で名前を取得する。
     *
     * @param int $id ID
     *
     * @return ?string 名前。行がなければ null
     */
    #[Attributes\FetchValue('?string', 'SELECT name FROM items WHERE id = {{ $id }}')]
    abstract public function nameOf(int $id): ?string;

    /**
     * ID の一覧に含まれる行の数を数える(int の結果を float の戻り値で返す)。
     *
     * @param list<int> $ids ID の一覧
     *
     * @return float 行の数
     */
    #[Attributes\FetchValue('int', 'SELECT count(*) FROM items WHERE id IN ({{ ...$ids }})')]
    abstract public function countOf(array $ids = [1, 2]): float;

    /**
     * 引数の値をそのまま返す(enum の既定値)。
     *
     * @param Size $size 大きさ
     *
     * @return string 大きさの値
     */
    #[Attributes\FetchValue('string', 'SELECT {{ $size }}')]
    abstract public function sizeValue(Size $size = Size::Large): string;

    /**
     * 引数の値をそのまま返す(名前空間の中で書いたグローバルな定数の既定値)。
     *
     * @param int $max 値
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int', 'SELECT {{ $max }}')]
    abstract public function maxValue(int $max = PHP_INT_MAX): int;

    /**
     * 1を返す。テンプレートに `SQL` で始まる行があるため、生成するコードの Nowdoc の終端の記号は `SQL` 以外になる。
     *
     * @return int 1
     */
    #[Attributes\FetchValue('int', "SELECT 1 AS\nSQL")]
    abstract public function markerInTemplate(): int;

    /**
     * すべての行の名前を、1行ずつ返す。
     *
     * @return \Generator<int, ItemRow, mixed, void> 行
     */
    #[Attributes\FetchIterator(ItemRow::class, 'SELECT id, name FROM items ORDER BY id')]
    abstract public function each(): \Generator;

    /**
     * 行の名前を変える。
     *
     * @param int $id ID
     * @param string $name 新しい名前
     *
     * @return int 変えた行の数
     */
    #[Attributes\Execute('UPDATE items SET name = {{ $name }} WHERE id = {{ $id }}')]
    abstract public function rename(int $id, string $name): int;

    /**
     * 行を削除する。
     *
     * @param int $id ID
     */
    #[Attributes\Execute('DELETE FROM items WHERE id = {{ $id }}')]
    abstract public function delete(int $id): void;

    /**
     * すべての行の名前を返す(手書きのメソッドから、protected の自動実装のメソッドを呼ぶ)。
     *
     * @return list<mixed> 名前
     */
    public function allNames(): array
    {
        return $this->names();
    }

    /**
     * すべての行の名前を返す。
     *
     * @return list<mixed> 名前
     */
    #[Attributes\FetchColumn('string', 'SELECT name FROM items ORDER BY id')]
    abstract protected function names(): array;
}
