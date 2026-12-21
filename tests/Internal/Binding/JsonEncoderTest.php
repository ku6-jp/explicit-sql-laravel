<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Binding;

use ExplicitSql\Exceptions\DataClassDefinitionException;
use ExplicitSql\Exceptions\SqlTemplateParameterException;
use ExplicitSql\Internal\Binding\Binder;
use ExplicitSql\Internal\Hydration\Hydrator;
use ExplicitSql\Internal\Template\BoundValue;
use ExplicitSql\Internal\Template\Node;
use ExplicitSql\Internal\Types\Context;
use ExplicitSql\Tests\Internal\Hydration\Fixtures\ArticleRow;
use ExplicitSql\Tests\Internal\Hydration\Fixtures\PostDoc;
use ExplicitSql\Tests\Internal\Types\Fixtures\IntStatus;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * JSON への変換(JsonEncoder。design.md 4.5、requirements.md 4.2「逆方向の変換」)。
 */
final class JsonEncoderTest extends \PHPUnit\Framework\TestCase
{
    /**
     * データクラスは、キーをスネークケースにした JSON のオブジェクトにする。埋め込みは接頭辞を付けて同じオブジェクトに入れ、
     * 入れ子の #[Json] は入れ子の JSON にする。get フックだけの仮想プロパティは対象外とする。
     */
    public function testDataClass(): void
    {
        $reply = self::post(2, 'b');
        $reply->score = 2.5;
        $reply->status = IntStatus::Inactive;
        $reply->createdAt = null;

        $post = self::post(1, 'a');
        $post->meta = ['k' => [1, new \DateTimeImmutable('2026-12-10 01:00:00', new \DateTimeZone('UTC'))]];
        $post->replies = [$reply];
        $post->address = new \ExplicitSql\Tests\Internal\Hydration\Fixtures\Address();

        $reflection = new \ReflectionClass($post->address);
        $reflection->getProperty('postalCode')->setValue($post->address, '100');
        $reflection->getProperty('prefecture')->setValue($post->address, '東京');

        $replyJson = '{"id":2,"title":"b","score":2.5,"status":0,"created_at":null,"meta":[],"replies":[],"addr_postal_code":null,"addr_pref":null}';
        self::assertSame(
            '{"id":1,"title":"a","score":1.5,"status":1,"created_at":"2026-12-10 10:00:00","meta":{"k":[1,"2026-12-10 10:00:00"]},"replies":[' . $replyJson . '],"addr_postal_code":"100","addr_pref":"東京"}',
            self::encode($post),
        );
    }

    /**
     * 配列の中のオブジェクトも変換する。バインドできる型は、バインドと同じ規則で変換する。
     */
    public function testArray(): void
    {
        self::assertSame(
            '[{"id":1,"title":"a","score":1.5,"status":1,"created_at":"2026-12-10 10:00:00","meta":[],"replies":[],"addr_postal_code":null,"addr_pref":null},1,"2026-12-10",null]',
            self::encode([self::post(1, 'a'), IntStatus::Active, \Brick\DateTime\LocalDate::of(2026, 12, 10), null]),
        );
    }

    /**
     * set フックだけの仮想プロパティは、値を読めないため対象外とする。#[Ignore] も対象外とする。
     */
    public function testHooks(): void
    {
        $row = new \ExplicitSql\Tests\Internal\Hydration\Fixtures\HookedRow();
        $row->email = 'A@X.COM';
        $row->fullName = 'Yamada Taro';

        self::assertSame('{"email":"a@x.com"}', self::encode($row));
    }

    /**
     * 読み込んだデータクラスを書き込むと、元の JSON に戻る(日時の形を除く)。
     */
    public function testRoundTrip(): void
    {
        $json = '{"id":1,"title":"a","score":1.5,"status":1,"created_at":"2026-12-10 10:00:00","meta":{"k":[1]},"replies":[],"addr_postal_code":"100","addr_pref":"東京"}';
        $article = new Hydrator()->all(ArticleRow::class, [['post' => $json, 'posts' => '[' . $json . ']', 'draft' => null]], self::context())[0];

        $bound = new BoundValue($article->posts, null, null, [ArticleRow::class, 'posts'], 1, null);
        self::assertSame('[' . $json . ']', new Binder()->bind([$bound], self::context())[0]);
    }

    /**
     * JSON に変換できない値と、メッセージに含まれる文字列。
     *
     * @return iterable<string, array{mixed, string}> 値と、メッセージに含まれる文字列
     */
    public static function failureProvider(): iterable
    {
        $uninitialized = new PostDoc();
        $infinite = self::post(1, 'a');
        $infinite->score = INF;

        yield 'uninitialized property' => [$uninitialized, PostDoc::class . '::$id is not initialized.'];
        yield 'infinite float' => [$infinite, 'Cannot bind the value: ' . PostDoc::class . ' cannot be encoded as JSON: Inf and NaN cannot be JSON encoded.'];
        yield 'enum without values' => [[\ExplicitSql\Tests\Internal\Binding\Fixtures\PureStatus::Active], 'is an enum without values. Only backed enums can be bound.'];
    }

    /**
     * JSON に変換できない値は、SqlTemplateParameterException とする。
     *
     * @param mixed $value 値
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('failureProvider')]
    public function testFailure(mixed $value, string $message): void
    {
        try {
            self::encode($value);
            self::fail('SqlTemplateParameterException was not thrown.');
        } catch (SqlTemplateParameterException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * データクラスとして使えないクラス(stdClass など)は、読み込みと同じく DataClassDefinitionException とする。
     */
    public function testDefinitionError(): void
    {
        $this->expectException(DataClassDefinitionException::class);
        $this->expectExceptionMessageMatches('/stdClass cannot be instantiated/');

        self::encode(['a' => new \stdClass()]);
    }

    /**
     * 値を json() のオプションで変換する。
     *
     * @param mixed $value 値
     *
     * @return int|string|bool|null バインドする値
     */
    private static function encode(mixed $value): int|string|bool|null
    {
        return new Binder()->bind([new BoundValue($value, Node::OPTION_JSON, null, null, 1, null)], self::context())[0];
    }

    /**
     * 返信と住所のない投稿を作る。
     *
     * @param int $id ID
     * @param string $title 表題
     *
     * @return PostDoc 投稿
     */
    private static function post(int $id, string $title): PostDoc
    {
        $post = new PostDoc();
        $post->id = $id;
        $post->title = $title;
        $post->score = 1.5;
        $post->status = IntStatus::Active;
        $post->createdAt = new \DateTimeImmutable('2026-12-10 10:00:00', new \DateTimeZone('Asia/Tokyo'));
        $post->meta = [];
        $post->replies = [];
        $post->address = null;

        return $post;
    }

    /**
     * テストに使う接続ごとの情報を作る。
     *
     * @return Context 接続ごとの情報(PostgreSQL、Asia/Tokyo)
     */
    private static function context(): Context
    {
        return new Context('pgsql', new \DateTimeZone('Asia/Tokyo'));
    }
}
