<?php

declare(strict_types=1);

namespace ExplicitSql\Attributes;

/**
 * クラス定数が、テンプレートから include できる部品であることを示す(requirements.md 3.2)。
 *
 * 部品は protected か public の定数に、Nowdoc でテンプレートを書く。
 *
 * ```php
 * #[Fragment]
 * protected const VISIBLE = <<<'SQL'
 *     {{ identifier($alias) }}.deleted_at IS NULL
 *     SQL;
 * ```
 */
#[\Attribute(\Attribute::TARGET_CLASS_CONSTANT)]
final class Fragment {}
