<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Hydration;

use ExplicitSql\Exceptions\ResultMappingException;
use ExplicitSql\Internal\Types\Context;

/**
 * 1つの結果の行を、データクラスに変換する(design.md 4.3)。
 *
 * 結果ごとに、最初の行のカラム名から対応表(値の項目ごとのカラム名)を作り、残りの行で使い回す。
 * JSON の中のクラスの計画では、カラムの代わりに JSON のオブジェクトのキーに対応させる。
 *
 * @internal
 */
final readonly class ResultMapper
{
    /**
     * 計画と対応表から作る。対応表は create() で作る。
     *
     * @param MappingPlan $plan データクラスの計画
     * @param array<int, string> $columns 値の項目の番号 => カラム名
     */
    private function __construct(
        private MappingPlan $plan,
        private array $columns,
    ) {}

    /**
     * 結果の最初の行のカラム名から対応表を作り、変換を作る。
     *
     * @param MappingPlan $plan データクラスの計画
     * @param array<array-key, mixed> $row 結果の最初の行(`PDO::FETCH_NAMED` で取得したもの)。JSON の中のクラスでは、JSON のオブジェクト
     *
     * @return self 変換
     *
     * @throws ResultMappingException 同じ名前のカラムが複数ある場合、カラムとプロパティが1対1に対応しない場合、カラムが足りない場合
     */
    public static function create(MappingPlan $plan, array $row): self
    {
        $class = $plan->root->class->name;
        // JSON の中では、メッセージの主語を JSON のオブジェクトとする(JsonObjectType が、どのデータクラスかを付ける)
        $head = $plan->json ? '' : sprintf('Cannot map the result to %s: ', $class);
        $noun = $plan->json ? 'key' : 'column';
        $columns = [];

        /** @var mixed $value カラムの値(配列かどうかだけを見る) */
        foreach ($row as $column => $value) {
            $column = (string) $column;
            // FETCH_NAMED では、同じ名前のカラムの値が配列にまとめられる(PDO はカラムの値として配列を返さない。requirements.md 4.1)
            // JSON の中では、配列は入れ子の JSON の値であり、キーは重ならない
            if (!$plan->json && is_array($value)) {
                throw new ResultMappingException(sprintf('%sthe result has %d columns named "%s". Give them different names with AS.', $head, count($value), $column));
            }

            $matches = self::match($plan, $column);
            if (count($matches) > 1) {
                throw new ResultMappingException(sprintf(
                    '%sthe %s "%s" corresponds to more than one property (%s). Use #[Column] or a different prefix of #[Embedded] to tell them apart.',
                    $head,
                    $noun,
                    $column,
                    implode(', ', array_map(static fn(int $index): string => $plan->values[$index]->describe(), $matches)),
                ));
            }

            if ($matches === []) {
                continue;
            }

            $index = $matches[0];
            if (array_key_exists($index, $columns)) {
                throw new ResultMappingException(sprintf('%sboth the %ss "%s" and "%s" correspond to %s.', $head, $noun, $columns[$index], $column, $plan->values[$index]->describe()));
            }

            $columns[$index] = $column;
        }

        $missing = array_filter($plan->values, static fn(ValueMember $member): bool => !array_key_exists($member->index, $columns));
        if ($missing !== []) {
            throw new ResultMappingException(sprintf(
                '%sthe %s has no %s for %s.',
                $head,
                $plan->json ? 'JSON object' : 'result',
                $noun,
                implode('; ', array_map(static fn(ValueMember $member): string => sprintf('%s (%s)', $member->describe(), $member->describeColumn($noun)), $missing)),
            ));
        }

        return new self($plan, $columns);
    }

    /**
     * 1行を、データクラスに変換する。
     *
     * @param array<array-key, mixed> $row 結果の行(最初の行と同じカラムを持つもの)
     * @param Context $context 接続ごとの情報(JSON の中では、ドライバ名が Context::JSON_DRIVER のもの)
     *
     * @return object データクラスのインスタンス
     *
     * @throws ResultMappingException 値を変換できない場合、NULL を nullable でないプロパティに入れる場合
     */
    public function map(array $row, Context $context): object
    {
        return $this->build($this->plan->root, $row, $context);
    }

    /**
     * カラム名に対応する値の項目を探す。
     *
     * @param MappingPlan $plan データクラスの計画
     * @param string $column カラム名
     *
     * @return list<int> 対応する値の項目の番号
     */
    private static function match(MappingPlan $plan, string $column): array
    {
        $matches = [];
        if (array_key_exists($column, $plan->columns)) {
            $matches[] = $plan->columns[$column];
        }

        foreach ($plan->properties as $prefix => $properties) {
            if ($prefix !== '' && (!str_starts_with($column, $prefix) || $column === $prefix)) {
                continue;
            }

            $index = $properties[ColumnName::toProperty(substr($column, strlen($prefix)))] ?? null;
            if ($index !== null) {
                $matches[] = $index;
            }
        }

        return $matches;
    }

    /**
     * クラスの計画に従って、インスタンスを作り、プロパティを設定する。
     *
     * @param ClassPlan $plan クラスの計画
     * @param array<array-key, mixed> $row 結果の行
     * @param Context $context 接続ごとの情報
     *
     * @return object インスタンス
     *
     * @throws ResultMappingException 値を変換できない場合、NULL を nullable でないプロパティに入れる場合
     */
    private function build(ClassPlan $plan, array $row, Context $context): object
    {
        $object = $plan->class->newInstanceWithoutConstructor();

        foreach ($plan->members as $member) {
            if ($member instanceof ValueMember) {
                $member->property->setValue($object, $this->value($member, $row, $context));
                continue;
            }

            // nullable の埋め込みは、対応するカラムがすべて NULL なら null にする(requirements.md 4.2「ユーザー定義型」)
            if ($member->nullable && $this->allNull($member->indexes, $row)) {
                $member->property->setValue($object, null);
                continue;
            }

            $member->property->setValue($object, $this->build($member->plan, $row, $context));
        }

        return $object;
    }

    /**
     * 値の項目の値を、カラムから取り出して変換する。
     *
     * @param ValueMember $member 値の項目
     * @param array<array-key, mixed> $row 結果の行
     * @param Context $context 接続ごとの情報
     *
     * @return mixed 変換した値
     *
     * @throws ResultMappingException 値を変換できない場合、NULL を nullable でないプロパティに入れる場合
     */
    private function value(ValueMember $member, array $row, Context $context): mixed
    {
        $noun = $this->plan->json ? 'key' : 'column';
        $column = $this->columns[$member->index];
        /** @var mixed $value DB のドライバが返した値 */
        $value = $row[$column] ?? null;

        if ($value === null) {
            if ($member->nullable) {
                return null;
            }

            throw new ResultMappingException(sprintf('Cannot map the %s "%s" to %s: the value is %s, but the property is not nullable.', $noun, $column, $member->describe(), $this->plan->json ? 'null' : 'NULL'));
        }

        try {
            /** @var mixed $converted 変換した値 */
            $converted = $member->handler->fromDatabase($value, $context);
        } catch (\ExplicitSql\Internal\Types\ConversionFailure $e) {
            throw new ResultMappingException(sprintf('Cannot map the %s "%s" to %s: %s', $noun, $column, $member->describe(), $e->getMessage()), 0, $e);
        }

        // JSON のカラムの変換は、値が JSON の null なら null を返す。SQL の NULL と同じ規則で扱う(requirements.md 4.2「JSON」)
        if ($converted === null && !$member->nullable) {
            throw new ResultMappingException(sprintf('Cannot map the %s "%s" to %s: the value is JSON null, but the property is not nullable.', $noun, $column, $member->describe()));
        }

        return $converted;
    }

    /**
     * 値の項目に対応するカラムが、すべて NULL かどうか。
     *
     * @param list<int> $indexes 値の項目の番号
     * @param array<array-key, mixed> $row 結果の行
     *
     * @return bool すべて NULL なら true
     */
    private function allNull(array $indexes, array $row): bool
    {
        foreach ($indexes as $index) {
            if (($row[$this->columns[$index]] ?? null) !== null) {
                return false;
            }
        }

        return true;
    }
}
