<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Console;

/**
 * 走査結果と生成したクラスを削除するコマンド(requirements.md 3.3、design.md 6.3)。開発環境の生成物も削除する。
 *
 * @internal
 */
#[\Symfony\Component\Console\Attribute\AsCommand(name: 'explicit-sql:clear')]
final class ClearCommand extends \Illuminate\Console\Command
{
    /**
     * コマンドの名前。
     *
     * @var string
     */
    protected $signature = 'explicit-sql:clear';

    /**
     * コマンドの説明。
     *
     * @var string
     */
    protected $description = 'Remove the generated DAO classes and the manifest';

    /**
     * 作る。
     *
     * @param \Illuminate\Contracts\Config\Repository $config 設定
     * @param \Illuminate\Filesystem\Filesystem $files ファイルの操作
     */
    public function __construct(
        private readonly \Illuminate\Contracts\Config\Repository $config,
        private readonly \Illuminate\Filesystem\Filesystem $files,
    ) {
        parent::__construct();
    }

    /**
     * 生成物を削除する。走査結果を最初に削除し、生成したクラスがない状態で本番環境と判定されないようにする。
     *
     * @return int 終了コード
     */
    public function handle(): int
    {
        $settings = \ExplicitSql\Internal\Generation\BuildSettings::fromConfig($this->config);
        $this->files->delete($settings->manifest);
        $this->files->deleteDirectory($settings->classes);
        $this->files->deleteDirectory($settings->development);

        $this->components->info('Explicit SQL generated DAO classes cleared successfully.');

        return self::SUCCESS;
    }
}
