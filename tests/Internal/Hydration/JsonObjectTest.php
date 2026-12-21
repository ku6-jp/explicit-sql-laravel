<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration;

use ExplicitSql\Exceptions\DataClassDefinitionException;
use ExplicitSql\Exceptions\ResultMappingException;
use ExplicitSql\Internal\Hydration\Hydrator;
use ExplicitSql\Internal\Types\Context;
use ExplicitSql\Tests\Internal\Hydration\Fixtures\AmountDoc;
use ExplicitSql\Tests\Internal\Hydration\Fixtures\AmountRow;
use ExplicitSql\Tests\Internal\Hydration\Fixtures\ArticleRow;
use ExplicitSql\Tests\Internal\Types\Fixtures\IntStatus;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * JSON のカラムの、データクラスへの変換(design.md 4.3、requirements.md 4.2「JSON」)。
 */
final class JsonObjectTest extends \PHPUnit\Framework\TestCase
{
    /**
     * JSON のオブジェクトを、キーから変換したプロパティに、型に合わせて変換して設定する。
     * 入れ子の #[Json] は解析済みの値を受け取り、自分自身を含むクラスも変換できる。
     */
    public function testObject(): void
    {
        $article = self::article(['post' => self::postJson(), 'posts' => '[]', 'draft' => null]);
        $post = $article->post;

        self::assertSame(1, $post->id);
        self::assertSame('a', $post->title);
        self::assertSame(1.5, $post->score);
        self::assertSame(IntStatus::Active, $post->status);
        // オフセットのある日時は、アプリケーションのタイムゾーンに変換する
        self::assertSame('2026-12-10 10:00:00+09:00', $post->createdAt?->format('Y-m-d H:i:sP'));
        self::assertSame(['k' => [1]], $post->meta);
        self::assertSame('100', $post->address?->postalCode);
        self::assertSame('東京', $post->address->prefecture);
        self::assertNull($article->draft);

        self::assertCount(1, $post->replies);
        $reply = $post->replies[0];
        self::assertSame(2, $reply->id);
        // JSON の整数は float のプロパティにも設定できる
        self::assertSame(2.0, $reply->score);
        self::assertNull($reply->createdAt);
        self::assertSame([], $reply->replies);
        // 埋め込みの値がすべて null なら、埋め込みを null にする
        self::assertNull($reply->address);
    }

    /**
     * `#[JsonListOf(クラス)] array` は、JSON の配列をデータクラスの配列にする。キーの並びが異なるオブジェクトも変換できる。
     */
    public function testList(): void
    {
        $reordered = '{"title":"c","id":3,"score":0,"status":0,"created_at":null,"meta":[],"replies":[],"addr_pref":null,"addr_postal_code":null}';
        $article = self::article(['post' => self::postJson(), 'posts' => '[' . self::postJson() . ',' . $reordered . ']', 'draft' => null]);

        self::assertCount(2, $article->posts);
        self::assertSame(1, $article->posts[0]->id);
        self::assertSame(3, $article->posts[1]->id);
        self::assertSame('c', $article->posts[1]->title);
    }

    /**
     * JSON の中の日時は、ドライバによらず、区切りの T、小数秒、Z と ±HH のオフセットを受け付ける。
     *
     * @return iterable<string, array{string, string}> JSON の中の日時と、変換した結果(Asia/Tokyo)
     */
    public static function dateTimeProvider(): iterable
    {
        yield 'space, no offset' => ['2026-12-10 10:00:00', '2026-12-10 10:00:00.000000+09:00'];
        yield 'T, Z' => ['2026-12-10T01:00:00Z', '2026-12-10 10:00:00.000000+09:00'];
        yield 'MySQL (6 digits)' => ['2026-12-10 10:00:00.500000', '2026-12-10 10:00:00.500000+09:00'];
        yield 'SQL Server (7 digits)' => ['2026-12-10T10:00:00.5000000+09:00', '2026-12-10 10:00:00.500000+09:00'];
        yield 'PostgreSQL (+HH:MM)' => ['2026-12-10T10:00:00.5+09:00', '2026-12-10 10:00:00.500000+09:00'];
        yield '+HH' => ['2026-12-10T01:00:00+00', '2026-12-10 10:00:00.000000+09:00'];
    }

    /**
     * JSON の中の日時を、共通の形で読む。
     *
     * @param string $value JSON の中の日時
     * @param string $expected 変換した結果(`Y-m-d H:i:s.uP`)
     */
    #[DataProvider('dateTimeProvider')]
    public function testDateTime(string $value, string $expected): void
    {
        $json = str_replace('"2026-12-10T01:00:00Z"', '"' . $value . '"', self::postJson());
        $article = self::article(['post' => $json, 'posts' => '[]', 'draft' => null]);

        self::assertSame($expected, $article->post->createdAt?->format('Y-m-d H:i:s.uP'));
    }

    /**
     * 大きな整数は、int の範囲なら int にし、範囲外なら例外とする。DECIMAL を文字列で出力すれば、BcMath\Number にできる。
     */
    public function testNumbers(): void
    {
        $doc = self::amount('{"amount":"12345678901234567890.5","big":9223372036854775807}');

        self::assertSame('12345678901234567890.5', (string) $doc->amount);
        self::assertSame(PHP_INT_MAX, $doc->big);
    }

    /**
     * JSON の値がデータクラスに合わない場合の、メッセージに含まれる文字列。
     *
     * @return iterable<string, array{string, string}> JSON と、メッセージに含まれる文字列
     */
    public static function errorProvider(): iterable
    {
        $doc = AmountDoc::class;
        $prefix = 'Cannot map the column "doc" to ' . AmountRow::class . '::$doc: ';

        yield 'float to BcMath\Number' => ['{"amount":1.5,"big":1}', $prefix . 'the JSON object does not match ' . $doc . ': Cannot map the key "amount" to ' . $doc . '::$amount: 1.5 cannot be converted to BcMath\Number: it is a float'];
        yield 'out of the int range' => ['{"amount":"1","big":92233720368547758070}', "Cannot map the key \"big\" to {$doc}::\$big: '92233720368547758070' cannot be converted to int: it is out of the int range."];
        yield 'missing key' => ['{"amount":"1"}', 'the JSON object has no key for ' . $doc . '::$big (a key whose name converts to "big" (e.g. "big")).'];
        yield 'array' => ['[1]', $prefix . 'a JSON array cannot be converted to ' . $doc . ': it is not a JSON object.'];
        yield 'string' => ['"x"', $prefix . "'x' cannot be converted to {$doc}: it is not a JSON object."];
        yield 'invalid JSON' => ['{', $prefix];
    }

    /**
     * JSON の値がデータクラスに合わない場合は、ResultMappingException とする。
     *
     * @param string $json JSON
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('errorProvider')]
    public function testError(string $json, string $message): void
    {
        try {
            self::amount($json);
            self::fail('ResultMappingException was not thrown.');
        } catch (ResultMappingException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * カラムの値が JSON の null なら、SQL の NULL と同じく、nullable なプロパティは null にする。
     */
    public function testJsonNull(): void
    {
        self::assertNull(self::article(['post' => self::postJson(), 'posts' => '[]', 'draft' => 'null'])->draft);
    }

    /**
     * JSON の null と、nullable でないプロパティ、メッセージに含まれる文字列。
     *
     * @return iterable<string, array{class-string, array<string, mixed>, string}> データクラス、行、メッセージに含まれる文字列
     */
    public static function jsonNullErrorProvider(): iterable
    {
        $article = ['post' => self::postJson(), 'posts' => '[]', 'draft' => null];
        $user = [
            'id' => 1,
            'name' => 'Alice',
            'created_at' => null,
            'UserCode' => 'U001',
            'tags' => 'null',
            'upper' => 'abc',
            'day' => '20261210',
        ];

        yield '#[Json] PostDoc' => [ArticleRow::class, [...$article, 'post' => 'null'], 'Cannot map the column "post" to ' . ArticleRow::class . '::$post: the value is JSON null, but the property is not nullable.'];
        yield '#[JsonListOf(PostDoc::class)] array' => [ArticleRow::class, [...$article, 'posts' => 'null'], 'Cannot map the column "posts" to ' . ArticleRow::class . '::$posts: the value is JSON null'];
        yield '#[Json] array' => [Fixtures\UserRow::class, $user, 'Cannot map the column "tags" to ' . Fixtures\UserRow::class . '::$tags: the value is JSON null'];
    }

    /**
     * カラムの値が JSON の null で、プロパティが nullable でなければ、ResultMappingException とする。
     *
     * @param class-string $class データクラス
     * @param array<string, mixed> $row 行
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('jsonNullErrorProvider')]
    public function testJsonNullError(string $class, array $row, string $message): void
    {
        try {
            new Hydrator()->all($class, [$row], self::context());
            self::fail('ResultMappingException was not thrown.');
        } catch (ResultMappingException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * float の範囲を超える JSON の中の数値は、float のプロパティでも例外とする(json_decode() が INF にするため)。
     */
    public function testFloatOutOfRange(): void
    {
        $json = str_replace('"score":1.5', '"score":1e400', self::postJson());

        try {
            self::article(['post' => $json, 'posts' => '[]', 'draft' => null]);
            self::fail('ResultMappingException was not thrown.');
        } catch (ResultMappingException $e) {
            self::assertStringContainsString('::$score: INF cannot be converted to float: the number in JSON is out of the float range.', $e->getMessage());
        }
    }

    /**
     * 入れ子の JSON に文字列があれば、解析せずに例外とする(text のカラムから作った入れ子など)。
     */
    public function testNestedJsonString(): void
    {
        $json = str_replace('"meta":{"k":[1]}', '"meta":"{\"k\":[1]}"', self::postJson());

        try {
            self::article(['post' => $json, 'posts' => '[]', 'draft' => null]);
            self::fail('ResultMappingException was not thrown.');
        } catch (ResultMappingException $e) {
            self::assertStringContainsString('::$meta', $e->getMessage());
        }
    }

    /**
     * JSON の中のクラスの定義の誤りは、DataClassDefinitionException とする。
     */
    public function testNestedDefinitionError(): void
    {
        $this->expectException(DataClassDefinitionException::class);

        new Hydrator()->all(Fixtures\Invalid\JsonNestedErrorRow::class, [['rows' => '[]']], self::context());
    }

    /**
     * ArticleRow に変換する。
     *
     * @param array<string, mixed> $row 行
     *
     * @return ArticleRow 変換した結果
     */
    private static function article(array $row): ArticleRow
    {
        return new Hydrator()->all(ArticleRow::class, [$row], self::context())[0];
    }

    /**
     * AmountRow に変換し、その JSON の中のオブジェクトを返す。
     *
     * @param string $json JSON
     *
     * @return AmountDoc JSON の中のオブジェクト
     */
    private static function amount(string $json): AmountDoc
    {
        return new Hydrator()->all(AmountRow::class, [['doc' => $json]], self::context())[0]->doc;
    }

    /**
     * PostDoc に変換できる JSON を作る(返信を1つ持つ)。
     *
     * @return string JSON
     */
    private static function postJson(): string
    {
        $reply = '{"id":2,"title":"b","score":2,"status":0,"created_at":null,"meta":[],"replies":[],"addr_postal_code":null,"addr_pref":null}';

        return '{"id":1,"title":"a","score":1.5,"status":1,"created_at":"2026-12-10T01:00:00Z","meta":{"k":[1]},"replies":[' . $reply . '],"addr_postal_code":"100","addr_pref":"東京"}';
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
