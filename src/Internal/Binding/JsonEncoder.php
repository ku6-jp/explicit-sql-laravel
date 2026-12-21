<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Binding;

use ExplicitSql\Internal\Hydration\ClassPlan;
use ExplicitSql\Internal\Hydration\ValueMember;
use ExplicitSql\Internal\Types\Context;
use ExplicitSql\Internal\Types\ConversionFailure;
use ExplicitSql\Internal\Types\TypeHandler;

/**
 * 値を JSON の文字列に変換する(`#[Json]` のプロパティ、`json()` のオプション。requirements.md 4.2「逆方向の変換」、design.md 4.5)。
 *
 * 値をたどって JSON にできる値に置き換えてから、JsonType で `json_encode()` する。
 * バインドできる型のオブジェクトは Binder と同じ変換を使い、それ以外のオブジェクトは、
 * Hydration の計画(JSON の中のクラスの計画)に従って、データクラスとして JSON のオブジェクトにする。
 *
 * @internal
 */
final readonly class JsonEncoder
{
    /** 値をそのまま JSON の値にする変換(プロパティの型が int / float / string / bool) */
    private const array PRIMITIVE_TYPES = [
        \ExplicitSql\Internal\Types\IntType::class,
        \ExplicitSql\Internal\Types\FloatType::class,
        \ExplicitSql\Internal\Types\StringType::class,
        \ExplicitSql\Internal\Types\BoolType::class,
    ];

    /** 値をたどって変換する変換(プロパティの型が mixed か、入れ子の `#[Json]`。JsonType は JSON の中の計画には現れないが、文字列にしないために含める) */
    private const array NESTED_TYPES = [
        \ExplicitSql\Internal\Types\MixedType::class,
        \ExplicitSql\Internal\Types\JsonType::class,
        \ExplicitSql\Internal\Types\DecodedJsonType::class,
        \ExplicitSql\Internal\Hydration\JsonObjectType::class,
    ];

    /**
     * 作る。
     *
     * @param \ExplicitSql\Internal\Hydration\PlanBuilder $plans 計画の組み立てとキャッシュ
     * @param \Closure(class-string): (TypeHandler|string) $objectHandler オブジェクトのクラスから、バインドの変換を選ぶ処理(Binder と共有する)。バインドできないクラスでは理由の文字列を返す
     */
    public function __construct(
        private \ExplicitSql\Internal\Hydration\PlanBuilder $plans,
        private \Closure $objectHandler,
    ) {}

    /**
     * 値を JSON の文字列に変換する。
     *
     * @param mixed $value 変換する値(null ではない)
     * @param Context $context 接続ごとの情報
     *
     * @return string JSON の文字列
     *
     * @throws ConversionFailure 値を変換できない場合
     * @throws \ExplicitSql\Exceptions\DataClassDefinitionException データクラスの定義が誤っている場合
     */
    public function encode(mixed $value, Context $context): string
    {
        return \ExplicitSql\Internal\Types\JsonType::encode($this->prepare($value, $context), $value);
    }

    /**
     * 値をたどって、JSON にできる値(スカラー、null、配列)に置き換える。
     *
     * @param mixed $value 値
     * @param Context $context 接続ごとの情報
     *
     * @return mixed JSON にできる値
     *
     * @throws ConversionFailure 値を変換できない場合
     */
    private function prepare(mixed $value, Context $context): mixed
    {
        if (is_array($value)) {
            return array_map(fn(mixed $item): mixed => $this->prepare($item, $context), $value);
        }

        if (!is_object($value)) {
            return $value;
        }

        $handler = ($this->objectHandler)($value::class);
        if ($handler instanceof TypeHandler) {
            return $handler->toDatabase($value, $context);
        }

        // 値を持たない enum は、データクラスでもないため、バインドと同じ理由で例外とする
        if ($value instanceof \UnitEnum) {
            throw new ConversionFailure($handler);
        }

        // バインドできる型でないオブジェクトは、データクラスとして変換する
        $plan = $this->plans->plan($value::class, true);
        $object = [];
        $this->writeMembers($plan->root, $value, $object, $context);

        return $object;
    }

    /**
     * データクラスのプロパティを、JSON のオブジェクトのキーと値にする。
     *
     * @param ClassPlan $plan クラスの計画
     * @param ?object $object インスタンス。null の埋め込みでは null(キーはすべて null にする)
     * @param array<string, mixed> $result JSON のオブジェクト(キーと値を加える)
     * @param Context $context 接続ごとの情報
     *
     * @throws ConversionFailure プロパティが初期化されていない場合、値を変換できない場合
     */
    private function writeMembers(ClassPlan $plan, ?object $object, array &$result, Context $context): void
    {
        foreach ($plan->members as $member) {
            $property = $member->property;
            // set フックだけの仮想プロパティは、値を読めないため対象外とする
            if ($property->isVirtual() && !$property->hasHook(\PropertyHookType::Get)) {
                continue;
            }

            if ($object !== null && !$property->isVirtual() && !$property->isInitialized($object)) {
                throw new ConversionFailure(sprintf('%s::$%s is not initialized.', $property->class, $property->name));
            }

            /** @var mixed $value プロパティの値 */
            $value = $object === null ? null : $property->getValue($object);

            if ($member instanceof ValueMember) {
                $result[$member->key()] = $value === null ? null : $this->memberValue($member, $value, $context);
                continue;
            }

            $this->writeMembers($member->plan, is_object($value) ? $value : null, $result, $context);
        }
    }

    /**
     * データクラスのプロパティの値を、そのプロパティの変換で JSON の値にする。
     *
     * @param ValueMember $member 値の項目
     * @param mixed $value プロパティの値(null ではない)
     * @param Context $context 接続ごとの情報
     *
     * @return mixed JSON の値
     *
     * @throws ConversionFailure 値を変換できない場合
     */
    private function memberValue(ValueMember $member, mixed $value, Context $context): mixed
    {
        $handler = $member->handler;

        // JSON の型を持つ値は、そのまま JSON の値にする(float を文字列にしない)
        if (in_array($handler::class, self::PRIMITIVE_TYPES, true)) {
            return $value;
        }

        // 入れ子の #[Json] は、文字列ではなく入れ子の JSON にする
        if (in_array($handler::class, self::NESTED_TYPES, true)) {
            return $this->prepare($value, $context);
        }

        return $handler->toDatabase($value, $context);
    }
}
