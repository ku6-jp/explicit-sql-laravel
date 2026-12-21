<?php

declare(strict_types=1);

namespace ExplicitSql\Exceptions;

/**
 * このライブラリが投げる例外であることを示す目印。
 *
 * このライブラリが定義する例外は、すべてこのインターフェースを実装する(requirements.md 3.5)。
 */
interface ExplicitSqlException extends \Throwable {}
