<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Template\Fixtures;

/**
 * 展開のテストで、プロパティの参照に使うクラス。
 */
final class ExpanderUser
{
    /** static のプロパティ(テンプレートからは参照できない) */
    public static int $count = 0;

    /** get フックの仮想プロパティ(テンプレートから参照できる) */
    public bool $hasName {
        get => $this->name !== '';
    }

    /**
     * テスト用の値を作る。
     *
     * @param string $name 名前
     * @param ?ExpanderUser $manager 上司(プロパティの連結の確認に使う)
     * @param string $memo private のプロパティ(テンプレートからは参照できない)
     */
    public function __construct(
        public string $name = 'taro',
        public ?ExpanderUser $manager = null,
        private string $memo = 'memo',
    ) {}

    /**
     * 存在しないプロパティを読んだときに値を返す(テンプレートはこれに頼らないことの確認に使う)。
     *
     * @param string $name プロパティ名
     *
     * @return string 常に 'magic'
     */
    public function __get(string $name): string
    {
        return 'magic';
    }

    /**
     * private のプロパティの値を返す。
     *
     * @return string private のプロパティの値
     */
    public function memo(): string
    {
        return $this->memo;
    }
}
