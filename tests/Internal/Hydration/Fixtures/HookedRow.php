<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

/**
 * set フックを持つプロパティのデータクラス。
 */
final class HookedRow
{
    /** 小文字に正規化するメールアドレス */
    public string $email {
        set(string $value) {
            $this->email = strtolower($value);
        }
    }

    /** 姓(fullName の set フックで設定する) */
    #[\ExplicitSql\Attributes\Ignore]
    public string $familyName = '';

    /** 氏名(値を保存しない仮想プロパティ。set フックで姓に振り分ける) */
    public string $fullName {
        set(string $value) {
            $this->familyName = explode(' ', $value)[0];
        }
    }
}
