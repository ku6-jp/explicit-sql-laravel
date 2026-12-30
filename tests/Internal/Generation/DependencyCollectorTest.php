<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation;

use ExplicitSql\Internal\Generation\DependencyCollector;

/**
 * DAO が依存するファイルの収集(requirements.md 3.3、design.md 5.5)。
 */
final class DependencyCollectorTest extends \PHPUnit\Framework\TestCase
{
    /**
     * DAO 自身、メソッドの引数と戻り値の型、アトリビュートの引数のクラス、部品の cast() の変換クラスを、たどって集める。ライブラリと vendor のクラスはたどらない。
     */
    public function testFiles(): void
    {
        $files = array_keys(new DependencyCollector()->files(Fixtures\ItemQueries::class));
        $tests = (string) realpath(__DIR__ . '/../..');

        self::assertSame(
            [
                $tests . '/Fixtures/ItemRow.php',
                $tests . '/Internal/Generation/Fixtures/ItemQueries.php',
                $tests . '/Internal/Generation/Fixtures/Size.php',
                $tests . '/Internal/Types/Fixtures/UpperCaster.php',
            ],
            $files,
        );
    }

    /**
     * 親クラス、インターフェース、トレイトもたどる。
     */
    public function testFilesOfFragmentsAndHierarchy(): void
    {
        $files = array_keys(new DependencyCollector()->files(\ExplicitSql\Tests\Internal\Template\Fixtures\FragmentChildDao::class));
        $fixtures = (string) realpath(__DIR__ . '/../Template/Fixtures');

        foreach (['FragmentChildDao.php', 'FragmentDao.php', 'FragmentInterface.php', 'FragmentTrait.php'] as $file) {
            self::assertContains($fixtures . '/' . $file, $files);
        }

        foreach ($files as $file) {
            self::assertStringNotContainsString('/vendor/', $file);
            self::assertStringNotContainsString('/src/', $file);
        }
    }

    /**
     * 記録した更新日時と、今のファイルの更新日時を比べる。
     */
    public function testUnchanged(): void
    {
        $files = new DependencyCollector()->files(Fixtures\ItemQueries::class);
        $since = max($files) + 1;

        self::assertTrue(DependencyCollector::unchanged($files, $since));
        $first = array_key_first($files);
        self::assertIsString($first);
        self::assertFalse(DependencyCollector::unchanged([$first => 1], $since));
        self::assertFalse(DependencyCollector::unchanged([__DIR__ . '/missing.php' => 1], $since));
    }

    /**
     * 記録した更新日時が、走査を始めた時刻と同じ秒か、それより後なら、更新日時が同じでも変更されたものとみなす。
     */
    public function testUnchangedWithinSameSecond(): void
    {
        $files = new DependencyCollector()->files(Fixtures\ItemQueries::class);
        $latest = max($files);

        self::assertTrue(DependencyCollector::settled($latest, $latest + 1));
        self::assertFalse(DependencyCollector::settled($latest, $latest));
        self::assertFalse(DependencyCollector::settled($latest, $latest - 1));
        self::assertFalse(DependencyCollector::unchanged($files, $latest));
    }
}
