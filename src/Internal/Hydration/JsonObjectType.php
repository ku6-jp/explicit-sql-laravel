<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Hydration;

use ExplicitSql\Internal\Types\Context;
use ExplicitSql\Internal\Types\ConversionFailure;

/**
 * JSON のデータクラス(とその配列)への変換(`#[Json] PostRow`、`#[JsonListOf(PostRow::class)] array`。requirements.md 4.2「JSON」、design.md 4.3)。
 *
 * マッピング計画を使うため、Types ではなく Hydration に置く。計画は、使うときに PlanBuilder から受け取る
 * (自分自身を含むクラスでも、計画の組み立てが終わるようにするため)。
 * 書き込みは JsonEncoder が行うため、このクラスでは扱わない。
 *
 * @internal
 */
final class JsonObjectType implements \ExplicitSql\Internal\Types\TypeHandler
{
    /**
     * JSON のオブジェクトのキーの並び => 対応表を作った変換
     *
     * @var array<string, ResultMapper>
     */
    private array $mappers = [];

    /**
     * 変換を作る。
     *
     * @param PlanBuilder $plans 計画の組み立てとキャッシュ
     * @param class-string $class データクラス
     * @param bool $list データクラスの配列に変換するかどうか(`#[JsonListOf(PostRow::class)] array`)
     * @param bool $decode 文字列を JSON として解析するかどうか(カラムの値なら true。JSON の中の値なら、解析済みの値を受け取るため false)
     */
    public function __construct(
        private readonly PlanBuilder $plans,
        private readonly string $class,
        private readonly bool $list,
        private readonly bool $decode,
    ) {}

    /**
     * {@inheritDoc}
     *
     * @return object|list<object>|null データクラスのインスタンス、またはその配列。カラムの値が JSON の null なら null(nullable かどうかは呼び出し側が判定する。design.md 4.4)
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): object|array|null
    {
        /** @var mixed $decoded 解析した JSON(型は、変換するときに検査する) */
        $decoded = $this->decode ? self::decode($value) : $value;
        // JSON の中の値の null は、呼び出し側が変換の前に扱うため、ここに届くのはカラムの値の JSON の null だけである
        if ($decoded === null) {
            return null;
        }
        // JSON の中の日時は、ドライバによらない共通の形で読む(requirements.md 4.2「JSON」)
        $json = $context->driver === Context::JSON_DRIVER ? $context : new Context(Context::JSON_DRIVER, $context->timezone);

        if (!$this->list) {
            return $this->map($decoded, $json, null);
        }

        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new ConversionFailure(sprintf('%s cannot be converted to a list of %s: it is not a JSON array.', self::describe($decoded), $this->class));
        }

        $objects = [];
        /** @var mixed $element 配列の要素(型は、変換するときに検査する) */
        foreach ($decoded as $index => $element) {
            $objects[] = $this->map($element, $json, $index);
        }

        return $objects;
    }

    /**
     * {@inheritDoc}
     *
     * @return never 常に例外を投げる(JSON への書き込みは JsonEncoder が行う)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): never
    {
        throw new \ExplicitSql\Exceptions\InternalErrorException('JsonObjectType does not bind values.');
    }

    /**
     * JSON の文字列を解析する。
     *
     * @param mixed $value カラムの値
     *
     * @return mixed 解析した値
     *
     * @throws ConversionFailure 文字列でない場合、JSON として解析できない場合
     */
    private static function decode(mixed $value): mixed
    {
        if (!is_string($value)) {
            throw new ConversionFailure(sprintf('%s cannot be decoded as JSON: it is not a string.', ConversionFailure::describe($value)));
        }

        try {
            // 64ビットの範囲を超える整数は、精度を失わないように文字列で受け取る(int への変換で例外になる)
            return json_decode($value, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ConversionFailure(sprintf('%s is not valid JSON: %s.', ConversionFailure::describe($value), $e->getMessage()), previous: $e);
        }
    }

    /**
     * JSON のオブジェクト1つを、データクラスに変換する。
     *
     * @param mixed $value 解析した JSON の値
     * @param Context $context JSON の中の値の変換に使う情報
     * @param ?int $index 配列の中の位置(エラーのメッセージに使う)。配列でなければ null
     *
     * @return object データクラスのインスタンス
     *
     * @throws ConversionFailure JSON のオブジェクトでない場合、データクラスに合わない場合
     */
    private function map(mixed $value, Context $context, ?int $index): object
    {
        $where = $index === null ? '' : sprintf(' at index %d', $index);
        // json_decode() は、空のオブジェクト {} も空の配列にする。それ以外の JSON の配列は list になる
        if (!is_array($value) || $value !== [] && array_is_list($value)) {
            throw new ConversionFailure(sprintf('%s%s cannot be converted to %s: it is not a JSON object.', self::describe($value), $where, $this->class));
        }

        try {
            $signature = implode("\0", array_keys($value));
            $this->mappers[$signature] ??= ResultMapper::create($this->plans->plan($this->class, true), $value);

            return $this->mappers[$signature]->map($value, $context);
        } catch (\ExplicitSql\Exceptions\ResultMappingException $e) {
            throw new ConversionFailure(sprintf('the JSON object%s does not match %s: %s', $where, $this->class, $e->getMessage()), previous: $e);
        }
    }

    /**
     * エラーのメッセージ用に、JSON の値を短く表す。
     *
     * @param mixed $value 解析した JSON の値
     *
     * @return string 値を表す文字列
     */
    private static function describe(mixed $value): string
    {
        if (!is_array($value)) {
            return ConversionFailure::describe($value);
        }

        return array_is_list($value) && $value !== [] ? 'a JSON array' : 'a JSON object';
    }
}
