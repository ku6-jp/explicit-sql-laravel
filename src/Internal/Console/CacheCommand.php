<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Console;

/**
 * 自動実装の DAO を走査して生成し、本番環境で使う生成物を書き出すコマンド(requirements.md 3.3、design.md 6.3)。
 *
 * 誤りがあれば、一覧をメッセージにした例外を投げる。その場合、既存の生成物には触れない。
 * 終了コードで返すと、`php artisan optimize` から実行したときに失敗が表示されないため、例外とする(requirements.md 3.3)。
 *
 * @internal
 */
#[\Symfony\Component\Console\Attribute\AsCommand(name: 'explicit-sql:cache')]
final class CacheCommand extends \Illuminate\Console\Command
{
    /**
     * コマンドの名前。
     *
     * @var string
     */
    protected $signature = 'explicit-sql:cache';

    /**
     * コマンドの説明。
     *
     * @var string
     */
    protected $description = 'Generate the auto-implemented DAO classes and the manifest for production';

    /**
     * 作る。
     *
     * @param \Illuminate\Contracts\Config\Repository $config 設定
     */
    public function __construct(
        private readonly \Illuminate\Contracts\Config\Repository $config,
    ) {
        parent::__construct();
    }

    /**
     * 走査と生成を行う。
     *
     * @return int 終了コード
     *
     * @throws \ExplicitSql\Exceptions\DaoGenerationException 誤りがある場合
     */
    public function handle(): int
    {
        $errors = new \ExplicitSql\Internal\Generation\CacheBuild(\ExplicitSql\Internal\Generation\BuildSettings::fromConfig($this->config))->run();
        if ($errors !== []) {
            throw new \ExplicitSql\Exceptions\DaoGenerationException("Explicit SQL could not generate the DAO classes. Fix the following errors:\n" . implode("\n", $errors));
        }

        $this->components->info('Explicit SQL DAO classes cached successfully.');

        return self::SUCCESS;
    }
}
