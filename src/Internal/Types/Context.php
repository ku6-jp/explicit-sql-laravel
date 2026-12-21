<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * 型の変換に使う、接続ごとの情報(design.md 4.4)。SqlExecutor が接続ごとに持つ。
 *
 * @internal
 */
final readonly class Context
{
    /** JSON の中の値を変換するときのドライバ名(日時は、ドライバによらない共通の形を受け付ける。requirements.md 4.2「JSON」) */
    public const string JSON_DRIVER = 'json';

    /**
     * 情報を作る。
     *
     * @param string $driver DB のドライバ名(Laravel の設定の `driver`。`pgsql`、`mysql` など)
     * @param \DateTimeZone $timezone アプリケーションのタイムゾーン(`config/app.php` の `timezone`)
     */
    public function __construct(
        public string $driver,
        public \DateTimeZone $timezone,
    ) {}
}
