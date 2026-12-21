<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Template;

/**
 * 展開(design.md 2.1 の⑤)で集めた、バインドする値1つ。
 *
 * 値はまだ型の変換をしていない。変換は Binding が行う(design.md 2.3、4.1)。
 *
 * @phpstan-import-type Option from Node
 *
 * @internal
 */
final readonly class BoundValue
{
    /**
     * バインドする値を作る。
     *
     * @param mixed $value PHP の値(まだ変換していない)
     * @param ?Option $option オプションの種類(Node の OPTION_*)。なしは null
     * @param ?string $argument オプションの引数(format の書式、cast のクラス名)。なしは null
     * @param ?array{class-string, string} $property 値を取り出したプロパティ([クラス名, プロパティ名])。プロパティから取り出していなければ null
     * @param int $line テンプレートの行番号(1から数える)。部品の中の値では、部品の中の行
     * @param ?string $fragment 値を埋め込んだ部品の名前(`宣言したクラス::定数名`)。入れ子の部品では最も内側の部品。部品の外なら null
     */
    public function __construct(
        public mixed $value,
        public ?int $option,
        public ?string $argument,
        public ?array $property,
        public int $line,
        public ?string $fragment,
    ) {}
}
