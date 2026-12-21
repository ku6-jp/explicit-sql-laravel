<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * JSON の中にある `#[Json]` の配列のプロパティ(入れ子の JSON)の変換(requirements.md 4.2「JSON」)。
 *
 * 外側の JSON を解析した結果の、解析済みの値(JSON の配列やオブジェクト)だけを受け付ける。
 * JSON の文字列が残っている場合は、もう一度解析せずに例外とする。
 * 書き込みは JsonEncoder が行うため、このクラスでは扱わない。
 *
 * @internal
 */
final class DecodedJsonType implements TypeHandler
{
    /**
     * {@inheritDoc}
     *
     * @return array<array-key, mixed> 解析済みの値
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            throw new ConversionFailure(sprintf(
                '%s is a string inside JSON, not a nested JSON array or object. Convert it to JSON in SQL before putting it into JSON (e.g. settings::json).',
                ConversionFailure::describe($value),
            ));
        }

        throw new ConversionFailure(sprintf('%s cannot be converted to array: it is not a JSON array or object.', ConversionFailure::describe($value)));
    }

    /**
     * {@inheritDoc}
     *
     * @return never 常に例外を投げる(JSON への書き込みは JsonEncoder が行う)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): never
    {
        throw new \ExplicitSql\Exceptions\InternalErrorException('DecodedJsonType does not bind values.');
    }
}
