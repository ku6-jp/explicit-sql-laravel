<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Execution;

use ExplicitSql\Attributes\Connection;

/**
 * DAO のクラスに指定した接続名(`#[Connection]`)を読み取る(requirements.md 3.3、design.md 4.6)。結果はクラスごとにキャッシュする。
 *
 * @internal
 */
final class DaoConnections
{
    /**
     * 読み取った結果(DAO のクラス => 接続名。指定がなければ null)。
     *
     * @var array<class-string, ?string>
     */
    private array $names = [];

    /**
     * DAO のクラスに指定した接続名を返す。クラス自身、親クラス、すべてのインターフェースから探す。
     *
     * @param class-string $class DAO のクラス
     *
     * @return ?string 接続名。指定がなければ null
     *
     * @throws \ExplicitSql\Exceptions\DaoDefinitionException 異なる接続名が2つ以上ある場合
     */
    public function name(string $class): ?string
    {
        if (array_key_exists($class, $this->names)) {
            return $this->names[$class];
        }

        return $this->names[$class] = self::read($class);
    }

    /**
     * DAO のクラスの `#[Connection]` を読み取る。
     *
     * @param class-string $class DAO のクラス
     *
     * @return ?string 接続名。指定がなければ null
     *
     * @throws \ExplicitSql\Exceptions\DaoDefinitionException 異なる接続名が2つ以上ある場合
     */
    private static function read(string $class): ?string
    {
        $reflection = new \ReflectionClass($class);

        // 指定した場所(クラス名) => 接続名。PHP のアトリビュートは継承されないため、さかのぼって探す
        $found = [];
        $classes = [$reflection];
        for ($parent = $reflection->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
            $classes[] = $parent;
        }

        foreach ($reflection->getInterfaceNames() as $interface) {
            $classes[] = new \ReflectionClass($interface);
        }

        foreach ($classes as $target) {
            foreach ($target->getAttributes(Connection::class) as $attribute) {
                $found[$target->getName()] = $attribute->newInstance()->name;
            }
        }

        $names = array_unique(array_values($found));
        if (count($names) > 1) {
            $places = [];
            foreach ($found as $place => $name) {
                $places[] = sprintf('"%s" on %s', $name, $place);
            }

            throw new \ExplicitSql\Exceptions\DaoDefinitionException(sprintf(
                'The DAO %s has different connections in #[Connection]: %s. Specify one connection name.',
                $class,
                implode(', ', $places),
            ));
        }

        return $names === [] ? null : $names[0];
    }
}
