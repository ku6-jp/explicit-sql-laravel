<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Binding;

use ExplicitSql\Exceptions\SqlTemplateParameterException;
use ExplicitSql\Internal\Template\BoundValue;
use ExplicitSql\Internal\Template\Node;
use ExplicitSql\Internal\Types\CastType;
use ExplicitSql\Internal\Types\Context;
use ExplicitSql\Internal\Types\ConversionFailure;
use ExplicitSql\Internal\Types\TypeHandler;

/**
 * 展開(⑤)で集めた値を、バインド値に変換する(design.md 4.5、requirements.md 4.2「逆方向の変換」)。
 *
 * SqlExecutor が接続ごとに1つ持つ。プロパティのアトリビュート、クラスごとの変換、書式ごとの変換、変換クラスのインスタンスを保存して使い回す。
 *
 * @internal
 */
final class Binder
{
    /** プロパティのアトリビュートの種類: `#[Json]`、`#[JsonListOf]`(書き込みでは、どちらも値をたどって JSON にする) */
    private const int ATTRIBUTE_JSON = 1;

    /** プロパティのアトリビュートの種類: `#[Cast]` */
    private const int ATTRIBUTE_CAST = 2;

    /** プロパティのアトリビュートの種類: `#[Format]` */
    private const int ATTRIBUTE_FORMAT = 3;

    /** プロパティのアトリビュートの種類: `#[Embedded]` */
    private const int ATTRIBUTE_EMBEDDED = 4;

    /**
     * 変換に関わるアトリビュートのクラス => 種類
     *
     * @var array<class-string, self::ATTRIBUTE_*>
     */
    private const array ATTRIBUTES = [
        \ExplicitSql\Attributes\Json::class => self::ATTRIBUTE_JSON,
        \ExplicitSql\Attributes\JsonListOf::class => self::ATTRIBUTE_JSON,
        \ExplicitSql\Attributes\Cast::class => self::ATTRIBUTE_CAST,
        \ExplicitSql\Attributes\Format::class => self::ATTRIBUTE_FORMAT,
        \ExplicitSql\Attributes\Embedded::class => self::ATTRIBUTE_EMBEDDED,
    ];

    /**
     * LIKE のエスケープ(エスケープ文字は `!`。Expander が `? ESCAPE '!'` を出力する。requirements.md 3.2)
     *
     * @var array<string, string>
     */
    private const array LIKE_ESCAPES = ['!' => '!!', '%' => '!%', '_' => '!_'];

    /**
     * SQL Server の LIKE のエスケープ(`[...]` が文字集合のワイルドカードになるため、`[` も含める)
     *
     * @var array<string, string>
     */
    private const array LIKE_ESCAPES_SQLSRV = ['!' => '!!', '%' => '!%', '_' => '!_', '[' => '!['];

    /**
     * 日時の種類(書式を指定できる型。`format()` と `#[Format]` に使う)
     *
     * @var list<class-string>
     */
    private const array DATE_TIME_TYPES = [
        \DateTimeInterface::class,
        \Brick\DateTime\LocalDate::class,
        \Brick\DateTime\LocalTime::class,
        \Brick\DateTime\LocalDateTime::class,
        \Brick\DateTime\YearMonth::class,
    ];

    /**
     * プロパティ(`クラス名::プロパティ名`) => 変換に関わるアトリビュート([種類, 引数])。なければ null
     *
     * 引数は、`#[Cast]` のクラス名と `#[Format]` の書式。ほかは null。
     *
     * @var array<string, ?array{self::ATTRIBUTE_*, ?string}>
     */
    private array $properties = [];

    /**
     * 値のクラス => その値の変換。バインドできないクラスでは、その理由(英文)
     *
     * @var array<class-string, TypeHandler|string>
     */
    private array $classHandlers = [];

    /**
     * 日時の種類と書式(`種類\0書式`) => 変換
     *
     * @var array<string, TypeHandler>
     */
    private array $formatHandlers = [];

    /**
     * 変換クラス => 変換(変換クラスのインスタンスは、クラスごとに1つを使い回す。design.md 4.4)
     *
     * @var array<class-string, CastType>
     */
    private array $casts = [];

    /** float の変換 */
    private readonly \ExplicitSql\Internal\Types\FloatType $float;

    /** JSON への変換 */
    private readonly JsonEncoder $json;

    /**
     * 変換を作る。
     *
     * @param \ExplicitSql\Internal\Hydration\PlanBuilder $plans データクラスの計画(JSON に書き込むデータクラスに使う。結果のマッピングと共有する)
     */
    public function __construct(\ExplicitSql\Internal\Hydration\PlanBuilder $plans = new \ExplicitSql\Internal\Hydration\PlanBuilder())
    {
        $this->float = new \ExplicitSql\Internal\Types\FloatType();
        $this->json = new JsonEncoder($plans, $this->objectHandler(...));
    }

    /**
     * 値の一覧を、バインド値の一覧に変換する。
     *
     * @param list<BoundValue> $values 展開で集めた値(`?` の順)
     * @param Context $context 接続ごとの情報
     *
     * @return list<int|string|bool|null> バインド値(`?` の順)
     *
     * @throws SqlTemplateParameterException 値を変換できない場合
     */
    public function bind(array $values, Context $context): array
    {
        $bindings = [];
        foreach ($values as $value) {
            $bindings[] = $this->bindValue($value, $context);
        }

        return $bindings;
    }

    /**
     * 1つの値を、バインド値に変換する(design.md 4.5 の順序)。
     *
     * @param BoundValue $bound 展開で集めた値
     * @param Context $context 接続ごとの情報
     *
     * @return int|string|bool|null バインド値
     *
     * @throws SqlTemplateParameterException 値を変換できない場合
     */
    private function bindValue(BoundValue $bound, Context $context): int|string|bool|null
    {
        try {
            // アトリビュートの組み合わせの誤りは、オプションがあっても検査する(プロパティの定義の誤りであるため)
            $attribute = $bound->property === null ? null : $this->propertyAttribute($bound->property[0], $bound->property[1]);
            /** @var mixed $value 利用者が渡した値(型は、変換するときに検査する) */
            $value = $bound->value;

            switch ($bound->option) {
                case null:
                    return $this->convert($value, $attribute, $context);
                case Node::OPTION_CONTAINS:
                    return '%' . $this->likeText($value, $attribute, $context) . '%';
                case Node::OPTION_STARTS_WITH:
                    return $this->likeText($value, $attribute, $context) . '%';
                case Node::OPTION_ENDS_WITH:
                    return '%' . $this->likeText($value, $attribute, $context);
                    // 変換のオプションがあれば、プロパティのアトリビュートは使わない(requirements.md 4.2)
                case Node::OPTION_FORMAT:
                    return $value === null ? null : $this->formatHandler($value, self::argument($bound), 'format()')->toDatabase($value, $context);
                case Node::OPTION_JSON:
                    return $value === null ? null : $this->json->encode($value, $context);
                case Node::OPTION_CAST:
                    // クラスは④で確かめている(design.md 4.4)
                    /** @var class-string<\ExplicitSql\Caster<mixed>> $class */
                    $class = self::argument($bound);

                    return $value === null ? null : $this->cast($class)->toDatabase($value, $context);
                default:
                    // 種類は型で限られており、すべての case を書いている。case を書き忘れると、この expect が満たされず Mago が警告する
                    // @mago-expect analysis:unreachable-switch-default
                    throw new \ExplicitSql\Exceptions\InternalErrorException('Unknown option.');
            }
        } catch (ConversionFailure $e) {
            $subject = $bound->property === null ? 'the value' : sprintf('%s::$%s', $bound->property[0], $bound->property[1]);

            throw new SqlTemplateParameterException(sprintf('Cannot bind %s: %s', $subject, $e->getMessage()), $bound->line, $bound->fragment, $e);
        }
    }

    /**
     * オプションの引数(format() の書式、cast() のクラス名)を取り出す。
     *
     * @param BoundValue $bound 展開で集めた値
     *
     * @return string オプションの引数
     */
    private static function argument(BoundValue $bound): string
    {
        return $bound->argument ?? throw new \ExplicitSql\Exceptions\InternalErrorException('The option has no argument.');
    }

    /**
     * プロパティのアトリビュートと、値の実際の型で変換する(オプションがない場合)。
     *
     * @param mixed $value 変換する値
     * @param ?array{self::ATTRIBUTE_*, ?string} $attribute 値を取り出したプロパティのアトリビュート。なければ null
     * @param Context $context 接続ごとの情報
     *
     * @return int|string|bool|null バインド値
     *
     * @throws ConversionFailure 値を変換できない場合
     */
    private function convert(mixed $value, ?array $attribute, Context $context): int|string|bool|null
    {
        if ($attribute !== null) {
            [$kind, $argument] = $attribute;

            // #[Embedded] は、値が null でも例外とする(中のプロパティを参照すべきことに変わりはないため)
            if ($kind === self::ATTRIBUTE_EMBEDDED) {
                throw new ConversionFailure('the property is #[Embedded], so it cannot be bound as a whole. Refer to each of its properties instead (e.g. {{ $user->address->postalCode }}).');
            }

            if ($value === null) {
                return null;
            }

            /** @var class-string<\ExplicitSql\Caster<mixed>> $argument #[Cast] のクラスは、アトリビュートを読むときに確かめている */
            return match ($kind) {
                self::ATTRIBUTE_JSON => $this->json->encode($value, $context),
                self::ATTRIBUTE_CAST => $this->cast($argument)->toDatabase($value, $context),
                self::ATTRIBUTE_FORMAT => $this->formatHandler($value, $argument, '#[Format]')->toDatabase($value, $context),
            };
        }

        if ($value === null || is_int($value) || is_string($value) || is_bool($value)) {
            return $value;
        }

        if (is_float($value)) {
            return $this->float->toDatabase($value, $context);
        }

        if (!is_object($value)) {
            throw new ConversionFailure(sprintf('%s cannot be bound.', ConversionFailure::describe($value)));
        }

        $handler = $this->objectHandler($value::class);
        if (is_string($handler)) {
            throw new ConversionFailure($handler);
        }

        return $handler->toDatabase($value, $context);
    }

    /**
     * LIKE のオプションの値を、通常の変換をしたうえでエスケープする(requirements.md 3.2、4.2)。
     *
     * @param mixed $value 変換する値(Expander が null と配列を除いている)
     * @param ?array{self::ATTRIBUTE_*, ?string} $attribute 値を取り出したプロパティのアトリビュート。なければ null
     * @param Context $context 接続ごとの情報
     *
     * @return string エスケープした文字列(`%` は付けない)
     *
     * @throws ConversionFailure 変換した結果が文字列でない場合
     */
    private function likeText(mixed $value, ?array $attribute, Context $context): string
    {
        $text = $this->convert($value, $attribute, $context);
        if (!is_string($text)) {
            throw new ConversionFailure(sprintf('LIKE options (contains(), startsWith(), endsWith()) require a string, but %s is converted to %s.', ConversionFailure::describe($value), get_debug_type($text)));
        }

        return strtr($text, $context->driver === 'sqlsrv' ? self::LIKE_ESCAPES_SQLSRV : self::LIKE_ESCAPES);
    }

    /**
     * 値のクラスから、変換を選ぶ(クラスごとに1回だけ。JsonEncoder と共有する)。
     *
     * @param class-string $class 値のクラス
     *
     * @return TypeHandler|string 変換。バインドできないクラスでは、その理由(英文)
     */
    private function objectHandler(string $class): TypeHandler|string
    {
        return $this->classHandlers[$class] ??= self::classHandler($class);
    }

    /**
     * 値のクラスから、変換を選ぶ(requirements.md 4.2 の表)。
     *
     * @param class-string $class 値のクラス
     *
     * @return TypeHandler|string 変換。バインドできないクラスでは、その理由(英文)
     */
    private static function classHandler(string $class): TypeHandler|string
    {
        // 利用者が定義した変換を、ほかの規則より優先する
        if (is_subclass_of($class, \ExplicitSql\DatabaseValue::class)) {
            return new \ExplicitSql\Internal\Types\DatabaseValueType($class);
        }

        if (is_subclass_of($class, \BackedEnum::class)) {
            return new \ExplicitSql\Internal\Types\BackedEnumType($class);
        }

        if (is_subclass_of($class, \UnitEnum::class)) {
            return sprintf('%s is an enum without values. Only backed enums can be bound.', $class);
        }

        if ($class === \BcMath\Number::class) {
            return new \ExplicitSql\Internal\Types\DecimalType();
        }

        foreach (self::DATE_TIME_TYPES as $type) {
            if (is_a($class, $type, true)) {
                return self::dateTimeHandler($type, null);
            }
        }

        return sprintf('%s cannot be bound. Implement %s in the class, or use #[Cast] or cast() to convert it.', $class, \ExplicitSql\DatabaseValue::class);
    }

    /**
     * 書式を指定した日時の変換を返す(`format()` と `#[Format]`)。
     *
     * @param mixed $value 変換する値(null ではない)
     * @param string $format 書式
     * @param string $source 書式を指定した方法(エラーのメッセージに使う。`format()` か `#[Format]`)
     *
     * @return TypeHandler 変換
     *
     * @throws ConversionFailure 値が日時でない場合
     */
    private function formatHandler(mixed $value, string $format, string $source): TypeHandler
    {
        foreach (self::DATE_TIME_TYPES as $type) {
            if ($value instanceof $type) {
                return $this->formatHandlers[$type . "\0" . $format] ??= self::dateTimeHandler($type, $format);
            }
        }

        throw new ConversionFailure(sprintf('%s requires a date-time value (DateTimeInterface or a brick/date-time type), but %s is given.', $source, ConversionFailure::describe($value)));
    }

    /**
     * 日時の種類の変換を作る。
     *
     * @param class-string $type 日時の種類(DATE_TIME_TYPES のいずれか)
     * @param ?string $format 書式。既定の書式なら null
     *
     * @return TypeHandler 変換
     */
    private static function dateTimeHandler(string $type, ?string $format): TypeHandler
    {
        return match ($type) {
            \Brick\DateTime\LocalDate::class => new \ExplicitSql\Internal\Types\LocalDateType($format),
            \Brick\DateTime\LocalTime::class => new \ExplicitSql\Internal\Types\LocalTimeType($format),
            \Brick\DateTime\LocalDateTime::class => new \ExplicitSql\Internal\Types\LocalDateTimeType($format),
            \Brick\DateTime\YearMonth::class => new \ExplicitSql\Internal\Types\YearMonthType($format),
            default => new \ExplicitSql\Internal\Types\DateTimeType(\DateTimeInterface::class, $format),
        };
    }

    /**
     * 変換クラスによる変換を返す。
     *
     * @param class-string<\ExplicitSql\Caster<mixed>> $class 変換クラス(使えるクラスであることは確かめてある)
     *
     * @return CastType 変換
     */
    private function cast(string $class): CastType
    {
        return $this->casts[$class] ??= new CastType(new \ReflectionClass($class)->newInstance());
    }

    /**
     * プロパティの、変換に関わるアトリビュートを読む(プロパティごとに1回だけ)。
     *
     * @param class-string $class 値を取り出したオブジェクトのクラス
     * @param string $name プロパティ名
     *
     * @return ?array{self::ATTRIBUTE_*, ?string} [種類, 引数]。なければ null
     *
     * @throws ConversionFailure アトリビュートが2つ以上ある場合、`#[Cast]` のクラスが使えない場合
     */
    private function propertyAttribute(string $class, string $name): ?array
    {
        $key = $class . '::' . $name;
        if (array_key_exists($key, $this->properties)) {
            return $this->properties[$key];
        }

        // 宣言されていないプロパティ(stdClass の動的なプロパティなど)は、アトリビュートなしとして扱う
        if (!property_exists($class, $name)) {
            return $this->properties[$key] = null;
        }

        $found = array_values(array_filter(
            new \ReflectionProperty($class, $name)->getAttributes(),
            static fn(\ReflectionAttribute $reflection): bool => array_key_exists($reflection->getName(), self::ATTRIBUTES),
        ));

        if ($found === []) {
            return $this->properties[$key] = null;
        }

        if (count($found) > 1) {
            $names = array_map(static fn(\ReflectionAttribute $a): string => '#[' . $a->getName() . ']', $found);

            throw new ConversionFailure(sprintf('the property has %s. Only one of #[Json], #[JsonListOf], #[Cast], #[Format] and #[Embedded] can be specified.', implode(', ', $names)));
        }

        $attribute = $found[0]->newInstance();
        $kind = self::ATTRIBUTES[$attribute::class];

        if ($attribute instanceof \ExplicitSql\Attributes\Cast) {
            $error = CastType::classError($attribute->class);
            if ($error !== null) {
                throw new ConversionFailure(sprintf('the class \%s given to #[Cast] %s.', $attribute->class, $error));
            }

            return $this->properties[$key] = [$kind, $attribute->class];
        }

        if ($attribute instanceof \ExplicitSql\Attributes\Format) {
            return $this->properties[$key] = [$kind, $attribute->format];
        }

        return $this->properties[$key] = [$kind, null];
    }
}
