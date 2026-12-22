<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * 変換クラス(`Caster`)による変換(requirements.md 4.2「ユーザー定義型」)。`#[Cast]` のプロパティと、テンプレートの cast() に使う。
 *
 * @internal
 *
 * @template T 変換クラスが扱う PHP の値の型(`Caster` の型引数)
 */
final readonly class CastType implements TypeHandler
{
    /**
     * 変換クラスのインスタンスを指定して作る。
     *
     * @param \ExplicitSql\Caster<T> $caster 変換クラスのインスタンス(クラスごとに1つを使い回す。design.md 4.4)
     */
    public function __construct(
        private \ExplicitSql\Caster $caster,
    ) {}

    /**
     * 変換クラスに使えるクラスかを確かめる(requirements.md 4.2。存在すること、`Caster` を実装していること、引数なしで生成できること)。
     *
     * テンプレートの cast() と、プロパティの `#[Cast]` の両方で使う。例外のメッセージの主語(どこで指定したクラスか)は呼び出し側で付ける。
     *
     * @param string $class 確かめるクラス名
     *
     * @return ?string 使えなければ、その理由(クラス名の後に続く英文。`does not exist` など)。使えれば null
     */
    public static function classError(string $class): ?string
    {
        if (!class_exists($class)) {
            return 'does not exist';
        }

        if (!is_subclass_of($class, \ExplicitSql\Caster::class)) {
            return sprintf('must implement %s', \ExplicitSql\Caster::class);
        }

        // 変換クラスは、引数のないコンストラクタで生成できるクラスに限る(requirements.md 4.2)
        $reflection = new \ReflectionClass($class);
        if (!$reflection->isInstantiable() || ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
            return 'must be instantiable without arguments';
        }

        return null;
    }

    /**
     * {@inheritDoc}
     *
     * @return mixed 変換クラスが返した値
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): mixed
    {
        return $this->caster->fromDatabase($value);
    }

    /**
     * {@inheritDoc}
     *
     * @return int|string|bool|null バインドする値。null は、変換クラスが null を返した場合
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): int|string|bool|null
    {
        return ScalarResult::toDatabase($this->caster->toDatabase($value), $this->caster::class . '::toDatabase()');
    }
}
