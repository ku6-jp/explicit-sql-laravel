<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * BackedEnum の変換(requirements.md 4.2「BackedEnum」)。
 *
 * 読み込みでは、背後の値の型(int か string)の規則で変換してから、対応する case を探す。該当する case がない値は例外とする。
 * 書き込みでは、->value をバインドする。
 *
 * @internal
 */
final readonly class BackedEnumType implements TypeHandler
{
    /** 背後の値が int かどうか(false なら string) */
    private bool $intBacked;

    /**
     * 背後の値 => case
     *
     * @var array<int|string, \BackedEnum>
     */
    private array $cases;

    /**
     * enum のクラスを指定して作る。
     *
     * case の一覧は、作るときに1回だけ読む。
     *
     * @param class-string<\BackedEnum> $class 変換先の enum
     */
    public function __construct(
        private string $class,
    ) {
        $enum = new \ReflectionEnum($class);
        $this->intBacked = (string) $enum->getBackingType() === 'int';
        $cases = [];
        foreach ($enum->getCases() as $case) {
            /** @var \BackedEnum $value */
            $value = $case->getValue();
            $cases[$value->value] = $value;
        }

        $this->cases = $cases;
    }

    /**
     * {@inheritDoc}
     *
     * @return \BackedEnum 変換した case
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): \BackedEnum
    {
        $backing = $this->intBacked ? IntType::toInt($value) : StringType::toString($value);

        return $this->cases[$backing] ?? throw new ConversionFailure(sprintf('%s is not a valid value of %s.', ConversionFailure::describe($value), $this->class));
    }

    /**
     * {@inheritDoc}
     *
     * @return int|string バインドする値(->value)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): int|string
    {
        if (!$value instanceof $this->class) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('BackedEnumType for %s cannot bind %s.', $this->class, get_debug_type($value)));
        }

        return $value->value;
    }
}
