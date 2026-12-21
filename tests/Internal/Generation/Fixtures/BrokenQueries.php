<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation\Fixtures;

use ExplicitSql\Attributes;
use ExplicitSql\Tests\Fixtures\ItemRow;

/**
 * メソッドの宣言に誤りのある DAO。メソッドごとに1つの誤りを持つ(テストは、メソッド名で誤りを確かめる)。
 */
#[Attributes\AutoImplement]
abstract class BrokenQueries extends \ExplicitSql\Dao
{
    /** 生成したクラスから参照できない定数 */
    private const int HIDDEN = 1;

    /**
     * 実行のアトリビュートがない。
     *
     * @return int 値
     */
    abstract public function noAttribute(): int;

    /**
     * 実行のアトリビュートが2つある。
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int', 'SELECT 1')]
    #[Attributes\FetchValueForWrite('int', 'SELECT 1')]
    abstract public function twoAttributes(): int;

    /**
     * 本体がある。
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int', 'SELECT 1')]
    public function withBody(): int
    {
        return self::HIDDEN;
    }

    /**
     * static メソッド。
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int', 'SELECT 1')]
    abstract public static function staticMethod(): int;

    /**
     * 参照で返す。
     *
     * @return array<int> 値
     */
    #[Attributes\FetchColumn('int', 'SELECT 1')]
    abstract public function &byReferenceReturn(): array;

    /**
     * 参照渡しの引数。
     *
     * @param int $id ID
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int', 'SELECT {{ $id }}')]
    abstract public function byReference(int &$id): int;

    /**
     * 可変長引数。
     *
     * @param int ...$ids ID
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int', 'SELECT {{ $ids }}')]
    abstract public function variadic(int ...$ids): int;

    /**
     * 型のない引数。
     *
     * @param mixed $id ID
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int', 'SELECT {{ $id }}')]
    abstract public function untyped($id): int;

    /**
     * 戻り値の型がない。
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int', 'SELECT 1')]
    abstract public function noReturnType();

    /**
     * オブジェクトの既定値。
     *
     * @param \DateTimeImmutable $at 日時
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int', 'SELECT {{ $at }}')]
    abstract public function objectDefault(\DateTimeImmutable $at = new \DateTimeImmutable('2026-01-01')): int;

    /**
     * private の定数の既定値。
     *
     * @param int $id ID
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int', 'SELECT {{ $id }}')]
    abstract public function privateDefault(int $id = self::HIDDEN): int;

    /**
     * テンプレートの変数が引数にない。引数がテンプレートで使われていない。
     *
     * @param int $id ID
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int', 'SELECT {{ $missing }}')]
    abstract public function variableMismatch(int $id): int;

    /**
     * 型の照合の誤り(配列をそのままバインドする)。
     *
     * @param list<int> $ids ID
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int', 'SELECT {{ $ids }}')]
    abstract public function typeMismatch(array $ids): int;

    /**
     * テンプレートの構文の誤り。
     *
     * @param bool $flag 条件
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int', 'SELECT 1 {% if $flag %}')]
    abstract public function syntaxError(bool $flag): int;

    /**
     * FetchOne の戻り値が nullable でない。
     *
     * @return ItemRow 行
     */
    #[Attributes\FetchOne(ItemRow::class, 'SELECT id, name FROM items')]
    abstract public function oneNotNullable(): ItemRow;

    /**
     * FetchOne の結果のクラスを、戻り値の型で返せない。
     *
     * @return ?\stdClass 行
     */
    #[Attributes\FetchOne(ItemRow::class, 'SELECT id, name FROM items')]
    abstract public function oneWrongClass(): ?\stdClass;

    /**
     * FetchAll の戻り値が array でない。
     *
     * @return iterable<ItemRow> 行
     */
    #[Attributes\FetchAll(ItemRow::class, 'SELECT id, name FROM items')]
    abstract public function allNotArray(): iterable;

    /**
     * FetchValue の型が null を返せるのに、戻り値の型が nullable でない。
     *
     * @return int 値
     */
    #[Attributes\FetchValue('?int', 'SELECT 1')]
    abstract public function valueNullable(): int;

    /**
     * FetchValue の型が誤っている。
     *
     * @return int 値
     */
    #[Attributes\FetchValue('int|string', 'SELECT 1')]
    abstract public function valueInvalid(): int;

    /**
     * FetchIterator の戻り値が Generator を受け付けない。
     *
     * @return array<ItemRow> 行
     */
    #[Attributes\FetchIterator(ItemRow::class, 'SELECT id, name FROM items')]
    abstract public function iteratorArray(): array;

    /**
     * Execute の戻り値が int でも void でもない。
     *
     * @return string 値
     */
    #[Attributes\Execute('DELETE FROM items')]
    abstract public function executeString(): string;
}
