<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Hydration;

/**
 * 計画の値の項目: 1つのカラムを、変換して1つのプロパティに設定する(design.md 4.3)。
 *
 * @internal
 */
final readonly class ValueMember
{
    /**
     * 値の項目を作る。
     *
     * @param \ReflectionProperty $property 設定するプロパティ
     * @param \ExplicitSql\Internal\Types\TypeHandler $handler 変換
     * @param bool $nullable null を設定できるかどうか(nullable の型と mixed)
     * @param int $index 計画の中の値の項目の番号(対応表のキー)
     * @param ?string $column `#[Column]` で明示したカラム名(接頭辞を付けたもの)。なければ null
     * @param string $prefix カラム名の接頭辞(`#[Embedded]` の接頭辞を外側から連結したもの)
     */
    public function __construct(
        public \ReflectionProperty $property,
        public \ExplicitSql\Internal\Types\TypeHandler $handler,
        public bool $nullable,
        public int $index,
        public ?string $column,
        public string $prefix,
    ) {}

    /**
     * エラーのメッセージ用に、プロパティを表す(`App\Rows\UserRow::$id`)。
     *
     * @return string プロパティを表す文字列
     */
    public function describe(): string
    {
        return sprintf('%s::$%s', $this->property->class, $this->property->name);
    }

    /**
     * エラーのメッセージ用に、対応するカラム(JSON の中ではキー)を表す。
     *
     * @param string $noun カラムを指す語(`column` か `key`)
     *
     * @return string カラムを表す文字列(`"user_id"`、`a column whose name converts to "userId" (e.g. "user_id")`)
     */
    public function describeColumn(string $noun = 'column'): string
    {
        if ($this->column !== null) {
            return sprintf('"%s"', $this->column);
        }

        $example = $this->prefix . ColumnName::fromProperty($this->property->name);
        if ($this->prefix === '') {
            return sprintf('a %s whose name converts to "%s" (e.g. "%s")', $noun, $this->property->name, $example);
        }

        return sprintf('a %s that starts with "%s" and whose rest converts to "%s" (e.g. "%s")', $noun, $this->prefix, $this->property->name, $example);
    }

    /**
     * JSON に書き込むときのキーを返す(requirements.md 4.2「逆方向の変換」)。
     *
     * @return string キー(`#[Column]` の名前か、プロパティ名をスネークケースにしたもの。接頭辞を付ける)
     */
    public function key(): string
    {
        return $this->column ?? $this->prefix . ColumnName::fromProperty($this->property->name);
    }
}
