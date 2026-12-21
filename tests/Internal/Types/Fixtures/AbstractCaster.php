<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types\Fixtures;

/**
 * 生成できない変換クラス(cast() のクラスの検査のテストに使う)。
 *
 * @implements \ExplicitSql\Caster<mixed>
 */
abstract class AbstractCaster implements \ExplicitSql\Caster {}
