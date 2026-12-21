<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Generation;

/**
 * 起動時に、自動実装の DAO の生成物を用意する(design.md 5.4〜5.7)。
 *
 * 走査結果のファイル(`generated.manifest`)があれば、それを読む(本番環境)。なければ、走査と差分の生成を行う(開発環境)。
 * どちらの場合も、例外は投げない。誤りは結果に記録し、DAO を取得したときに投げる。
 *
 * @phpstan-import-type CachedManifest from CacheBuild
 *
 * @internal
 */
final class DaoRegistry
{
    /**
     * 生成物を用意する。
     *
     * @param BuildSettings $settings 走査と生成の設定
     *
     * @return DaoEntries 走査と生成の結果
     */
    public static function load(BuildSettings $settings): DaoEntries
    {
        /** @var ?CachedManifest $manifest */
        $manifest = FileWriter::read($settings->manifest);
        if ($manifest === null) {
            return new DevelopmentBuild($settings)->run();
        }

        if ($manifest['version'] !== $settings->version) {
            $message = sprintf(
                'The generated classes of Explicit SQL (%s) were created by version %s, but version %s is installed. Run "php artisan explicit-sql:cache".',
                $settings->manifest,
                $manifest['version'],
                $settings->version,
            );

            return new DaoEntries(true, [], [], array_fill_keys(array_keys($manifest['daos']), $message));
        }

        $files = [];
        foreach ($manifest['daos'] as $dao => $file) {
            $files[$dao] = $settings->classes . DIRECTORY_SEPARATOR . $file;
        }

        return new DaoEntries(true, $files, [], []);
    }
}
