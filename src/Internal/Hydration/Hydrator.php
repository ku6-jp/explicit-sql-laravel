<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Hydration;

use ExplicitSql\Exceptions\ResultMappingException;
use ExplicitSql\Internal\Types\Context;

/**
 * 取得した行を、データクラスや指定した型の値に変換する(design.md 4.1 の④、4.3)。SqlExecutor が使う入り口。
 *
 * 行数やカラム数の検査(fetchOne の2行以上など)は、SqlExecutor が行う。
 *
 * @internal
 */
final readonly class Hydrator
{
    /**
     * 作る。
     *
     * @param PlanBuilder $plans 計画の組み立てとキャッシュ
     */
    public function __construct(
        private PlanBuilder $plans = new PlanBuilder(),
    ) {}

    /**
     * 結果の全行を、データクラスに変換する。
     *
     * @template T of object
     *
     * @param class-string<T> $class データクラス
     * @param list<array<array-key, mixed>> $rows 結果の行(`PDO::FETCH_NAMED` で取得したもの)
     * @param Context $context 接続ごとの情報
     *
     * @return list<T> データクラスのインスタンス
     *
     * @throws \ExplicitSql\Exceptions\DataClassDefinitionException データクラスの定義が誤っている場合
     * @throws ResultMappingException 結果がデータクラスに合わない場合
     */
    public function all(string $class, array $rows, Context $context): array
    {
        // 0行でも、データクラスの定義の誤りには気づけるようにする
        $plan = $this->plans->plan($class);
        if ($rows === []) {
            return [];
        }

        $mapper = ResultMapper::create($plan, $rows[0]);
        $objects = [];
        foreach ($rows as $row) {
            /** @var T $object 計画は $class から組み立てたため、$class のインスタンスになる */
            $object = $mapper->map($row, $context);
            $objects[] = $object;
        }

        return $objects;
    }

    /**
     * 結果の最初の行から、1行ずつ変換する処理を作る(fetchIterator で使う)。
     *
     * @param string $class データクラス
     * @param array<array-key, mixed> $firstRow 結果の最初の行
     *
     * @return ResultMapper 1行ずつ変換する処理
     *
     * @throws \ExplicitSql\Exceptions\DataClassDefinitionException データクラスの定義が誤っている場合
     * @throws ResultMappingException 結果のカラムがデータクラスに合わない場合
     */
    public function mapper(string $class, array $firstRow): ResultMapper
    {
        return ResultMapper::create($this->plans->plan($class), $firstRow);
    }

    /**
     * fetchValue / fetchColumn の値を、型の文字列で指定した型に変換する。
     *
     * @param string $type 型の文字列(`?int` など)
     * @param mixed $value 結果のカラムの値
     * @param Context $context 接続ごとの情報
     *
     * @return mixed 変換した値
     *
     * @throws \ExplicitSql\Exceptions\DataClassDefinitionException 型の文字列が誤っている場合
     * @throws ResultMappingException 値を変換できない場合、NULL を nullable でない型にする場合
     */
    public function value(string $type, mixed $value, Context $context): mixed
    {
        [$handler, $nullable] = $this->plans->valueType($type);

        if ($value === null) {
            if ($nullable) {
                return null;
            }

            throw new ResultMappingException(sprintf("Cannot convert the result to '%s': the value is NULL, but the type is not nullable. Use '?%s' to allow NULL.", $type, ltrim($type, '?')));
        }

        // FETCH_NAMED では、同じ名前のカラムの値が配列にまとめられる(requirements.md 4.1)
        if (is_array($value)) {
            throw new ResultMappingException(sprintf("Cannot convert the result to '%s': the result has %d columns with the same name.", $type, count($value)));
        }

        try {
            return $handler->fromDatabase($value, $context);
        } catch (\ExplicitSql\Internal\Types\ConversionFailure $e) {
            throw new ResultMappingException(sprintf("Cannot convert the result to '%s': %s", $type, $e->getMessage()), 0, $e);
        }
    }

    /**
     * fetchValue の結果が0行の場合の値を返す(requirements.md 3.1)。型が nullable なら null とし、そうでなければ例外とする。
     *
     * @param string $type 型の文字列(`?int` など)
     *
     * @return null 型が nullable の場合
     *
     * @throws \ExplicitSql\Exceptions\DataClassDefinitionException 型の文字列が誤っている場合
     * @throws ResultMappingException 型が nullable でない場合
     */
    public function noRow(string $type): null
    {
        [, $nullable] = $this->plans->valueType($type);
        if (!$nullable) {
            throw new ResultMappingException(sprintf("Cannot convert the result to '%s': the result has no rows, but the type is not nullable. Use '?%s' to allow no rows.", $type, ltrim($type, '?')));
        }

        return null;
    }

    /**
     * fetchColumn の型の文字列を確かめる。0行でも、型の文字列の誤りに気づけるようにするため。
     *
     * @param string $type 型の文字列(`?int` など)
     *
     * @throws \ExplicitSql\Exceptions\DataClassDefinitionException 型の文字列が誤っている場合
     */
    public function checkValueType(string $type): void
    {
        $this->plans->valueType($type);
    }
}
