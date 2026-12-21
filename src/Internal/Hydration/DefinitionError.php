<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Hydration;

/**
 * データクラスの定義の誤りを、TypeResolver から PlanBuilder に伝える例外。
 *
 * 呼び出し側が、どのクラスのどのプロパティかを付けて DataClassDefinitionException に包み直す。外には出ない前提である。
 *
 * @internal
 */
final class DefinitionError extends \LogicException implements \ExplicitSql\Exceptions\ExplicitSqlException {}
