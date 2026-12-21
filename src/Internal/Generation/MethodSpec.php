<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Generation;

/**
 * 自動実装するメソッドの情報(design.md 5.3.1)。
 *
 * @phpstan-import-type Resolution from \ExplicitSql\Internal\Template\Node
 *
 * @internal
 */
final readonly class MethodSpec
{
    /** 実行の種類: 1行(Executor のメソッド名) */
    public const string ONE = 'fetchOne';

    /** 実行の種類: 全行 */
    public const string ALL = 'fetchAll';

    /** 実行の種類: 1つの値 */
    public const string VALUE = 'fetchValue';

    /** 実行の種類: 1カラム */
    public const string COLUMN = 'fetchColumn';

    /** 実行の種類: 1行ずつ */
    public const string ITERATOR = 'fetchIterator';

    /** 実行の種類: 行を返さない SQL */
    public const string EXECUTE = 'execute';

    /**
     * 作る。
     *
     * @param \ReflectionMethod $method 抽象メソッド
     * @param self::ONE|self::ALL|self::VALUE|self::COLUMN|self::ITERATOR|self::EXECUTE $kind 実行の種類
     * @param bool $forWrite 書き込み用の接続を使うか(ForWrite 版)
     * @param ?string $target 結果のデータクラス(fetchOne / fetchAll / fetchIterator)か、型の文字列(fetchValue / fetchColumn)。execute では null
     * @param string $sql SQL のテンプレート
     * @param Resolution $resolution 部品の解決の結果
     */
    public function __construct(
        public \ReflectionMethod $method,
        public string $kind,
        public bool $forWrite,
        public ?string $target,
        public string $sql,
        public array $resolution,
    ) {}

    /**
     * 誤りのメッセージに使うメソッドの名前を返す。
     *
     * @return string `宣言したクラス::メソッド名`
     */
    public function name(): string
    {
        return $this->method->getDeclaringClass()->getName() . '::' . $this->method->getName();
    }
}
