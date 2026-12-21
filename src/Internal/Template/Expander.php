<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Template;

use ExplicitSql\Exceptions\SqlTemplateParameterException;

/**
 * テンプレートの展開(design.md 2.1 の⑤)。
 *
 * 部品の解決の結果(④)とパラメータから、プレースホルダ(`?`)を含む SQL と、バインドする値の一覧を作る。
 * 値の型の変換はしない(Binding が行う。design.md 2.3 の分担)。
 *
 * @phpstan-import-type Resolution from Node
 * @phpstan-import-type ResolvedFragment from Node
 * @phpstan-import-type IncludeNode from Node
 * @phpstan-import-type AnyNode from Node
 * @phpstan-import-type Condition from Node
 * @phpstan-import-type Value from Node
 * @phpstan-import-type Access from Node
 * @phpstan-import-type MatchNode from Node
 * @phpstan-import-type RowsNode from Node
 * @phpstan-import-type SpreadNode from Node
 * @phpstan-import-type OutputNode from Node
 *
 * @internal
 */
final class Expander
{
    /** LIKE のオプションで出力するプレースホルダ。エスケープ文字はどの DB でも同じ `!` とする(requirements.md 3.2) */
    private const string LIKE_PLACEHOLDER = "? ESCAPE '!'";

    /**
     * LIKE のオプションの種類。
     *
     * @var list<int>
     */
    private const array LIKE_OPTIONS = [Node::OPTION_CONTAINS, Node::OPTION_STARTS_WITH, Node::OPTION_ENDS_WITH];

    /**
     * プロパティを読めるか(public で、static でない)の結果のキャッシュ。キーは「クラス名::プロパティ名」。
     *
     * @var array<string, bool>
     */
    private array $readableProperties = [];

    /** 組み立て中の SQL(expand() の呼び出しごとに作り直す) */
    private string $sql = '';

    /**
     * 集めたバインドする値。
     *
     * @var list<BoundValue>
     */
    private array $values = [];

    /**
     * 展開中の範囲(テンプレート自身、または部品の中)の変数。部品の中では、部品の値の引数。
     *
     * @var array<array-key, mixed>
     */
    private array $parameters = [];

    /**
     * 展開中の範囲の変数のうち、外側でプロパティから取り出した値の、そのプロパティ([クラス名, プロパティ名])。部品の値の引数で引き継ぐ。
     *
     * @var array<string, ?array{class-string, string}>
     */
    private array $parameterProperties = [];

    /**
     * 展開中の範囲の識別子の引数(部品の中でだけ使う。引数名 => include に書いたリテラル)。
     *
     * @var array<string, string>
     */
    private array $identifiers = [];

    /**
     * 展開中の範囲の include の対応(部品名 => 部品の ID)。
     *
     * @var array<string, string>
     */
    private array $includes = [];

    /** 展開中の部品の ID(`宣言したクラス::定数名`。BoundValue に持たせる)。部品の外なら null */
    private ?string $fragment = null;

    /**
     * 解決した部品(部品の ID => 部品)。
     *
     * @var array<string, ResolvedFragment>
     */
    private array $fragments = [];

    /**
     * 部品の解決の結果とパラメータから、SQL とバインドする値を作る。
     *
     * @param Resolution $resolution テンプレートの部品の解決の結果(④の結果)
     * @param array<array-key, mixed> $parameters パラメータ(変数名 => 値)
     *
     * @return Expansion SQL とバインドする値
     *
     * @throws SqlTemplateParameterException パラメータが誤っている場合
     */
    public function expand(array $resolution, array $parameters): Expansion
    {
        $this->checkParameterNames($resolution['analysis']['variables'], $parameters);

        $this->sql = '';
        $this->values = [];
        $this->parameters = $parameters;
        $this->parameterProperties = [];
        $this->identifiers = [];
        $this->includes = $resolution['includes'];
        $this->fragments = $resolution['fragments'];
        $this->fragment = null;

        try {
            $this->visitNodes($resolution['analysis']['tree']);

            return new Expansion($this->sql, $this->values);
        } finally {
            // 渡されたオブジェクトを持ち続けないようにする
            $this->sql = '';
            $this->values = [];
            $this->parameters = [];
            $this->parameterProperties = [];
            $this->identifiers = [];
            $this->includes = [];
            $this->fragments = [];
            $this->fragment = null;
        }
    }

    /**
     * テンプレートが参照する変数と、パラメータのキーの過不足を検査する(requirements.md 3.1)。
     *
     * 実行されない分岐の中の参照も含め、テンプレート全体を対象とする。
     *
     * @param array<string, int> $variables 参照する変数名と、最初に参照した行(③の集計)
     * @param array<array-key, mixed> $parameters パラメータ
     *
     * @throws SqlTemplateParameterException 参照する変数がパラメータにない場合、使われないパラメータがある場合
     */
    private function checkParameterNames(array $variables, array $parameters): void
    {
        foreach ($variables as $name => $line) {
            if (array_key_exists($name, $parameters)) {
                continue;
            }

            throw new SqlTemplateParameterException(sprintf('Parameter "%s" is referenced in the template but was not passed.', $name), $line);
        }

        $unused = array_diff_key($parameters, $variables);
        if ($unused !== []) {
            throw new SqlTemplateParameterException(sprintf(
                'Parameter(s) %s were passed but are not used in the template.',
                implode(', ', array_map(static fn(int|string $key): string => sprintf('"%s"', $key), array_keys($unused))),
            ));
        }
    }

    /**
     * ノードのリストを順に展開する。
     *
     * @param list<AnyNode> $nodes 展開するノード
     *
     * @throws SqlTemplateParameterException パラメータが誤っている場合
     */
    private function visitNodes(array $nodes): void
    {
        foreach ($nodes as $node) {
            $this->visitNode($node);
        }
    }

    /**
     * ノードを1つ展開する。
     *
     * @param AnyNode $node 展開するノード
     *
     * @throws SqlTemplateParameterException パラメータが誤っている場合
     */
    private function visitNode(array $node): void
    {
        switch ($node['type']) {
            case Node::TEXT:
                $this->sql .= $node['text'];
                return;

            case Node::OUTPUT:
                $this->expandOutput($node);
                return;

            case Node::SPREAD:
                $this->expandSpread($node);
                return;

            case Node::ROWS:
                $this->expandRows($node);
                return;

            case Node::IF:
                /** @var list<AnyNode> $branch */
                $branch = $this->evaluate($node['condition'], $node['line']) ? $node['then'] : $node['else'] ?? [];
                $this->visitNodes($branch);
                return;

            case Node::MATCH:
                $this->expandMatch($node);
                return;

            case Node::IDENTIFIER:
                // 識別子の引数は④で、部品の中だけで使われ、使える文字に合うリテラルが渡されていることを確かめている
                if (!array_key_exists($node['name'], $this->identifiers)) {
                    throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('The identifier argument "%s" was not resolved.', $node['name']));
                }

                $this->sql .= $this->identifiers[$node['name']];
                return;

            case Node::INCLUDE:
                $this->expandInclude($node);
                return;

            default:
                // 種類は型で限られており、すべての case を書いている。case を書き忘れると、この expect が満たされず Mago が警告する
                // @mago-expect analysis:unreachable-switch-default
                throw new \ExplicitSql\Exceptions\InternalErrorException('Unknown node type.');
        }
    }

    /**
     * 部品の埋め込み(`{% include %}`)を展開する(design.md 2.3)。
     *
     * 部品は、部品の引数だけを変数とする新しい範囲で展開する。引数の過不足と種類は④で検査済みである。
     *
     * @param IncludeNode $node 展開するノード
     *
     * @throws SqlTemplateParameterException 値の引数を読めない場合、部品の中でパラメータの誤りがあった場合(部品の名前を付ける)
     */
    private function expandInclude(array $node): void
    {
        if (!array_key_exists($node['name'], $this->includes)) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('Fragment %s was not resolved.', $node['name']));
        }

        $id = $this->includes[$node['name']];
        $fragment = $this->fragments[$id];

        $parameters = [];
        $properties = [];
        $identifiers = [];
        foreach ($node['arguments'] as $name => $argument) {
            if ($argument['kind'] === Node::ARGUMENT_LITERAL) {
                $identifiers[$name] = $argument['literal'];
                continue;
            }

            // 値の引数は、外側の範囲で読む
            /** @var mixed $value 利用者が渡した値(部品の中で使うときに検査する) */
            [$value, $property] = $this->resolve($argument['value'], $node['line']);
            $parameters[$name] = $value;
            $properties[$name] = $property;
        }

        $outer = [$this->parameters, $this->parameterProperties, $this->identifiers, $this->includes, $this->fragment];
        $this->parameters = $parameters;
        $this->parameterProperties = $properties;
        $this->identifiers = $identifiers;
        $this->includes = $fragment['includes'];
        $this->fragment = $id;

        try {
            $this->visitNodes($fragment['analysis']['tree']);
        } catch (SqlTemplateParameterException $e) {
            // 入れ子の部品では、最も内側の部品の名前を残す
            throw $e->fragment === null ? $e->withFragment($id) : $e;
        } finally {
            [$this->parameters, $this->parameterProperties, $this->identifiers, $this->includes, $this->fragment] = $outer;
        }
    }

    /**
     * 値の埋め込み(`{{ $v }}` とオプション付き)を展開する。
     *
     * @param OutputNode $node 展開するノード
     *
     * @throws SqlTemplateParameterException オプションなしや LIKE に配列を渡した場合、LIKE に null を渡した場合
     */
    private function expandOutput(array $node): void
    {
        /** @var mixed $value 利用者が渡した値(型は Binding が検査する) */
        [$value, $property] = $this->resolve($node['value'], $node['line']);
        $option = $node['option'];
        $isLike = in_array($option, self::LIKE_OPTIONS, true);

        if (($option === null || $isLike) && is_array($value)) {
            throw new SqlTemplateParameterException(
                sprintf('%s is an array. Use {{ ...%s }} to expand an array in an IN clause.', self::describe($node['value']), self::describe($node['value'])),
                $node['line'],
            );
        }

        if ($isLike && $value === null) {
            throw new SqlTemplateParameterException(
                sprintf('%s is null. LIKE with null never matches; check for null with {%% if %s !== null %%}.', self::describe($node['value']), self::describe($node['value'])),
                $node['line'],
            );
        }

        $this->sql .= $isLike ? self::LIKE_PLACEHOLDER : '?';
        $this->values[] = new BoundValue($value, $option, $node['argument'], $property, $node['line'], $this->fragment);
    }

    /**
     * 配列の展開(`{{ ...$ids }}`)を展開する。空配列は、空集合を返すサブクエリにする(requirements.md 3.2)。
     *
     * @param SpreadNode $node 展開するノード
     *
     * @throws SqlTemplateParameterException 値が null や配列以外の場合、要素に null がある場合
     */
    private function expandSpread(array $node): void
    {
        /** @var mixed $items 利用者が渡した値(配列であることは、この後で検査する) */
        [$items] = $this->resolve($node['value'], $node['line']);

        if ($items === null) {
            throw new SqlTemplateParameterException(
                sprintf('%s is null. To skip the condition, check for null with {%% if %s !== null %%}.', self::describe($node['value']), self::describe($node['value'])),
                $node['line'],
            );
        }

        if (!is_array($items)) {
            throw new SqlTemplateParameterException(sprintf('%s must be an array to expand, %s given.', self::describe($node['value']), get_debug_type($items)), $node['line']);
        }

        if ($items === []) {
            $this->sql .= $node['sqlType'] === null ? 'SELECT NULL WHERE 1 = 0' : sprintf('SELECT CAST(NULL AS %s) WHERE 1 = 0', $node['sqlType']);
            return;
        }

        $placeholders = [];
        /** @var mixed $item 配列の要素(型は Binding が検査する) */
        foreach ($items as $key => $item) {
            if ($item === null) {
                throw new SqlTemplateParameterException(
                    sprintf('%s contains null at key %s. NOT IN with null never matches any row, so null elements are not allowed.', self::describe($node['value']), var_export($key, true)),
                    $node['line'],
                );
            }

            $placeholders[] = '?';
            $this->values[] = new BoundValue($item, null, null, null, $node['line'], $this->fragment);
        }

        $this->sql .= implode(', ', $placeholders);
    }

    /**
     * 行の展開(`{{ rows($users, 'id', 'name') }}`)を展開する(requirements.md 3.2)。
     *
     * @param RowsNode $node 展開するノード
     *
     * @throws SqlTemplateParameterException 値が null、配列以外、空の場合、行が null や配列とオブジェクト以外の場合、項目がない場合
     */
    private function expandRows(array $node): void
    {
        /** @var mixed $rows 利用者が渡した値(配列であることは、この後で検査する) */
        [$rows] = $this->resolve($node['value'], $node['line']);

        if (!is_array($rows)) {
            throw new SqlTemplateParameterException(sprintf('%s must be an array of rows, %s given.', self::describe($node['value']), get_debug_type($rows)), $node['line']);
        }

        if ($rows === []) {
            throw new SqlTemplateParameterException(
                sprintf('%s is empty. rows() cannot produce valid SQL for no rows; check that the array is not empty before executing.', self::describe($node['value'])),
                $node['line'],
            );
        }

        $groups = [];
        $group = '(' . implode(', ', array_fill(0, count($node['fields']), '?')) . ')';

        /** @var mixed $row 行(配列かオブジェクトであることは、この後で検査する) */
        foreach ($rows as $key => $row) {
            if (is_array($row)) {
                foreach ($node['fields'] as $field) {
                    if (!array_key_exists($field, $row)) {
                        throw new SqlTemplateParameterException(sprintf('The row at key %s of %s has no element "%s".', var_export($key, true), self::describe($node['value']), $field), $node['line']);
                    }

                    $this->values[] = new BoundValue($row[$field], null, null, null, $node['line'], $this->fragment);
                }
            } elseif (is_object($row)) {
                foreach ($node['fields'] as $field) {
                    $error = $this->propertyError($row, $field);
                    if ($error !== null) {
                        throw new SqlTemplateParameterException(sprintf('The row at key %s of %s %s', var_export($key, true), self::describe($node['value']), $error), $node['line']);
                    }

                    // テンプレートに書かれた項目名で読むため、動的なプロパティアクセスになる(存在と可視性は propertyError() で確かめた)
                    // @mago-expect analysis:string-member-selector,ambiguous-object-property-access
                    $this->values[] = new BoundValue($row->{$field}, null, null, [$row::class, $field], $node['line'], $this->fragment);
                }
            } else {
                throw new SqlTemplateParameterException(
                    sprintf('Each row of %s must be an array or an object, %s given at key %s.', self::describe($node['value']), get_debug_type($row), var_export($key, true)),
                    $node['line'],
                );
            }

            $groups[] = $group;
        }

        $this->sql .= implode(', ', $groups);
    }

    /**
     * 候補からの選択(`{% match %}`)を展開する(requirements.md 3.2)。
     *
     * @param MatchNode $node 展開するノード
     *
     * @throws SqlTemplateParameterException 値の型が誤っている場合、一致する分岐も default もない場合
     */
    private function expandMatch(array $node): void
    {
        /** @var mixed $subject 利用者が渡した値(int / string / null であることは、この後で検査する) */
        [$subject] = $this->resolve($node['subject'], $node['line']);

        if ($subject !== null && !is_int($subject) && !is_string($subject)) {
            throw new SqlTemplateParameterException(
                sprintf(
                    '%s must be an int, a string or null in {%% match %%}, %s given.%s',
                    self::describe($node['subject']),
                    get_debug_type($subject),
                    $subject instanceof \UnitEnum ? sprintf(' For an enum, write {%% match %s->value %%} (or ->name for an enum without values).', self::describe($node['subject'])) : '',
                ),
                $node['line'],
            );
        }

        // ラベルの型は構文解析でそろえている(requirements.md 3.4)ため、最初のラベルで判定できる
        $firstArm = $node['arms'][0] ?? null;
        if ($subject !== null && $firstArm !== null && is_int($subject) !== is_int($firstArm['values'][0])) {
            throw new SqlTemplateParameterException(
                sprintf(
                    '%s is %s, but the {%% case %%} labels are %s. The value is compared with "===", so it can never match.',
                    self::describe($node['subject']),
                    get_debug_type($subject),
                    is_int($firstArm['values'][0]) ? 'int' : 'string',
                ),
                $node['line'],
            );
        }

        foreach ($node['arms'] as $arm) {
            if (!in_array($subject, $arm['values'], true)) {
                continue;
            }

            /** @var list<AnyNode> $body */
            $body = $arm['body'];
            $this->visitNodes($body);
            return;
        }

        if ($node['default'] === null) {
            throw new SqlTemplateParameterException(
                sprintf('No {%% case %%} matched %s (%s), and there is no {%% default %%}.', self::describe($node['subject']), var_export($subject, true)),
                $node['line'],
            );
        }

        /** @var list<AnyNode> $default */
        $default = $node['default'];
        $this->visitNodes($default);
    }

    /**
     * 条件を評価する。`&&` と `||` は短絡評価する(design.md 2.3)。
     *
     * @param Condition $condition 評価する条件
     * @param int $line 条件を書いた `{% if` の行番号
     *
     * @return bool 条件の結果
     *
     * @throws SqlTemplateParameterException bool の判定に bool 以外を渡した場合など
     */
    private function evaluate(array $condition, int $line): bool
    {
        switch ($condition['type']) {
            case Node::COND_BOOL:
                /** @var mixed $value 利用者が渡した値(bool であることは、この後で検査する) */
                [$value] = $this->resolve($condition['value'], $line);
                if (!is_bool($value)) {
                    throw new SqlTemplateParameterException(
                        sprintf('%s must be a bool in {%% if %%}, %s given. Values are not converted to bool; use "!== null" to check for null.', self::describe($condition['value']), get_debug_type($value)),
                        $line,
                    );
                }

                return $value;

            case Node::COND_IS_NULL:
                /** @var mixed $value 利用者が渡した値(null かどうかだけを見る) */
                [$value] = $this->resolve($condition['value'], $line);

                return $condition['negated'] ? $value !== null : $value === null;

            case Node::COND_NOT:
                /** @var Condition $operand */
                $operand = $condition['operand'];

                return !$this->evaluate($operand, $line);

            case Node::COND_AND:
                /** @var list<Condition> $operands */
                $operands = $condition['operands'];
                foreach ($operands as $operand) {
                    if (!$this->evaluate($operand, $line)) {
                        return false;
                    }
                }

                return true;

            case Node::COND_OR:
                /** @var list<Condition> $operands */
                $operands = $condition['operands'];
                foreach ($operands as $operand) {
                    if ($this->evaluate($operand, $line)) {
                        return true;
                    }
                }

                return false;

            default:
                // 種類は型で限られており、すべての case を書いている。case を書き忘れると、この expect が満たされず Mago が警告する
                // @mago-expect analysis:unreachable-switch-default
                throw new \ExplicitSql\Exceptions\InternalErrorException('Unknown condition type.');
        }
    }

    /**
     * 値(変数と、そのプロパティや要素の参照)を読む。
     *
     * @param Value $value 読む値
     * @param int $line 値を参照した行番号
     *
     * @return array{mixed, ?array{class-string, string}} 読んだ値と、最後にプロパティから読んだ場合はそのプロパティ([クラス名, プロパティ名])
     *
     * @throws SqlTemplateParameterException 途中の値が参照できない型の場合、プロパティや要素がない場合
     */
    private function resolve(array $value, int $line): array
    {
        /** @var mixed $current たどっている途中の値(型は、プロパティや要素を読む前に検査する) */
        $current = $this->parameters[$value['name']];
        // 部品の値の引数は、外側で取り出したプロパティの情報を引き継ぐ(design.md 2.3)
        $property = $this->parameterProperties[$value['name']] ?? null;

        foreach ($value['path'] as $index => $access) {
            if ($access['access'] === Node::ACCESS_PROPERTY) {
                $name = (string) $access['key'];
                if (!is_object($current)) {
                    throw new SqlTemplateParameterException(sprintf('Cannot read property "%s" of %s, because it is %s.', $name, self::describePrefix($value, $index), get_debug_type($current)), $line);
                }

                $error = $this->propertyError($current, $name);
                if ($error !== null) {
                    throw new SqlTemplateParameterException(sprintf('%s %s', self::describePrefix($value, $index), $error), $line);
                }

                $property = [$current::class, $name];
                // テンプレートに書かれたプロパティ名で読むため、動的なプロパティアクセスになる(存在と可視性は propertyError() で確かめた)
                // @mago-expect analysis:string-member-selector,ambiguous-object-property-access
                /** @var mixed $current */
                $current = $current->{$name};
                continue;
            }

            $key = $access['key'];
            if (!is_array($current)) {
                throw new SqlTemplateParameterException(
                    sprintf('Cannot read element [%s] of %s, because it is %s. Only arrays support "[...]".', var_export($key, true), self::describePrefix($value, $index), get_debug_type($current)),
                    $line,
                );
            }

            if (!array_key_exists($key, $current)) {
                throw new SqlTemplateParameterException(sprintf('%s has no element [%s].', self::describePrefix($value, $index), var_export($key, true)), $line);
            }

            $property = null;
            /** @var mixed $current */
            $current = $current[$key];
        }

        return [$current, $property];
    }

    /**
     * オブジェクトに、読めるプロパティ(public で、static でない)があるかを確かめる。
     *
     * `__get()` には頼らない(design.md 2.3)。
     * 例外のメッセージの主語(どの値のプロパティか)は呼び出し側で付ける。説明の文字列を、エラーのときだけ組み立てるため。
     *
     * @param object $object 調べるオブジェクト
     * @param string $name プロパティ名
     *
     * @return ?string 読めなければ、その理由(主語の後に続く英文)。読めれば null
     */
    private function propertyError(object $object, string $name): ?string
    {
        if (!property_exists($object, $name)) {
            return sprintf('(%s) has no property "%s".', $object::class, $name);
        }

        $cacheKey = $object::class . '::' . $name;
        if (!array_key_exists($cacheKey, $this->readableProperties)) {
            $reflection = new \ReflectionProperty($object, $name);
            $this->readableProperties[$cacheKey] = $reflection->isPublic() && !$reflection->isStatic();
        }

        if (!$this->readableProperties[$cacheKey]) {
            return sprintf('(%s): property "%s" must be public and non-static to be used in a template.', $object::class, $name);
        }

        return null;
    }

    /**
     * 値の参照のうち、途中までをエラーのメッセージ用に表す。
     *
     * @param Value $value 表す値
     * @param int $length 含める経路の数(0 なら変数だけ)
     *
     * @return string テンプレートの書き方で表した、途中までの値
     */
    private static function describePrefix(array $value, int $length): string
    {
        return self::describe(['name' => $value['name'], 'path' => array_slice($value['path'], 0, $length)]);
    }

    /**
     * 値の参照を、エラーのメッセージ用にテンプレートの書き方で表す(`$row['user']->name` など)。
     *
     * @param Value $value 表す値
     *
     * @return string テンプレートの書き方で表した値
     */
    private static function describe(array $value): string
    {
        $text = '$' . $value['name'];
        foreach ($value['path'] as $access) {
            $text .= $access['access'] === Node::ACCESS_PROPERTY ? '->' . $access['key'] : '[' . var_export($access['key'], true) . ']';
        }

        return $text;
    }
}
