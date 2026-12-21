<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Template;

use ExplicitSql\Exceptions\SqlTemplateSyntaxException;

/**
 * テンプレートの構文解析(design.md 2.1 の②)。
 *
 * 字句解析のトークン列から、構文木(design.md 2.2)を作る。手書きの再帰下降で解析する。
 * 構文の細部は requirements.md 3.4 の「構文の細部」に従う。
 *
 * @phpstan-import-type AnyNode from Node
 * @phpstan-import-type IdentifierNode from Node
 * @phpstan-import-type Value from Node
 * @phpstan-import-type Access from Node
 * @phpstan-import-type Condition from Node
 * @phpstan-import-type MatchArm from Node
 * @phpstan-import-type LiteralArgument from Node
 * @phpstan-import-type ValueArgument from Node
 * @phpstan-import-type Option from Node
 *
 * @internal
 */
final class Parser
{
    /**
     * 値を1つだけ受け取るオプションの名前と種類。
     *
     * @var array<string, Option>
     */
    private const array SINGLE_VALUE_OPTIONS = [
        'contains' => Node::OPTION_CONTAINS,
        'startsWith' => Node::OPTION_STARTS_WITH,
        'endsWith' => Node::OPTION_ENDS_WITH,
        'json' => Node::OPTION_JSON,
    ];

    /**
     * `{{ }}` の中で呼べる関数(オプション、identifier、rows)の名前。
     *
     * @var list<string>
     */
    private const array FUNCTIONS = ['contains', 'startsWith', 'endsWith', 'json', 'format', 'cast', 'identifier', 'rows'];

    /**
     * 解析中のトークン列(parse() の呼び出しごとに設定する)。
     *
     * @var list<Token>
     */
    private array $tokens = [];

    /** 次に読むトークンの位置 */
    private int $pos = 0;

    /**
     * トークン列から構文木を作る。
     *
     * @param list<Token> $tokens 字句解析の結果。最後は TokenType::End
     *
     * @return list<AnyNode> テンプレート全体のノードのリスト
     *
     * @throws SqlTemplateSyntaxException テンプレートの構文が誤っている場合
     */
    public function parse(array $tokens): array
    {
        $this->tokens = $tokens;
        $this->pos = 0;

        [$nodes] = $this->parseBody([], '', 0);

        return $nodes;
    }

    /**
     * 終わりを示すタグ(`{% endif %}` など)か、テンプレートの終わりまでのノードを読む。
     *
     * 終わりを示すタグは、`{%` とキーワードまで読み、残り(`%}` など)は呼び出し側が読む。
     *
     * @param list<string> $terminators 終わりを示すキーワード(テンプレートの最上位なら空)
     * @param string $opener 開いたタグのキーワード(エラーのメッセージに使う。最上位なら空文字列)
     * @param int $openLine 開いたタグの行番号(エラーのメッセージに使う)
     *
     * @return array{list<AnyNode>, string} ノードのリストと、読んだ終わりのキーワード(最上位なら空文字列)
     *
     * @throws SqlTemplateSyntaxException 構文が誤っている場合、終わりのタグがないままテンプレートが終わった場合
     */
    private function parseBody(array $terminators, string $opener, int $openLine): array
    {
        $nodes = [];

        while (true) {
            $token = $this->next();

            switch ($token->type) {
                case TokenType::Text:
                    $nodes[] = ['type' => Node::TEXT, 'line' => $token->line, 'text' => $token->value];
                    break;

                case TokenType::OutputStart:
                    $nodes[] = $this->parseOutput($token->line);
                    break;

                case TokenType::BlockStart:
                    $keyword = $this->expect(TokenType::Name, 'a keyword after "{%"');
                    if (in_array($keyword->value, $terminators, true)) {
                        return [$nodes, $keyword->value];
                    }

                    $nodes[] = match ($keyword->value) {
                        'if' => $this->parseIf($token->line),
                        'match' => $this->parseMatch($token->line),
                        'include' => $this->parseInclude($token->line),
                        default => throw $this->unexpectedTag($keyword, $terminators),
                    };
                    break;

                case TokenType::End:
                    if ($terminators !== []) {
                        throw new SqlTemplateSyntaxException(
                            sprintf('Unclosed {%% %s %%} opened on line %d. Expected %s.', $opener, $openLine, self::describeTags($terminators)),
                            $token->line,
                        );
                    }

                    return [$nodes, ''];

                default:
                    // 字句解析の結果では、区切りの外に現れるのは上記の種類だけである
                    throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('Unexpected token %s outside of tags.', $token->type->name));
            }
        }
    }

    /**
     * `{{` の後を読み、値の埋め込みのノードを作る。
     *
     * @param int $line `{{` の行番号
     *
     * @return AnyNode OUTPUT、SPREAD、ROWS、IDENTIFIER のいずれかのノード
     *
     * @throws SqlTemplateSyntaxException 構文が誤っている場合
     */
    private function parseOutput(int $line): array
    {
        $token = $this->peek();

        if ($token->type === TokenType::Ellipsis) {
            $this->next();
            $value = $this->parseValue();
            $sqlType = $this->peek()->type === TokenType::SqlType ? $this->next()->value : null;
            $node = ['type' => Node::SPREAD, 'line' => $line, 'value' => $value, 'sqlType' => $sqlType];
        } elseif ($token->type === TokenType::Variable) {
            $node = ['type' => Node::OUTPUT, 'line' => $line, 'value' => $this->parseValue(), 'option' => null, 'argument' => null];
        } elseif ($token->type === TokenType::Name) {
            $node = $this->parseFunction($line);
        } else {
            throw $this->unexpected($token, 'a variable, "..." or a function name after "{{"');
        }

        $this->expect(TokenType::OutputEnd, '"}}"');

        return $node;
    }

    /**
     * `{{` の中の関数の呼び出し(オプション、identifier、rows)を読む。
     *
     * @param int $line `{{` の行番号
     *
     * @return AnyNode OUTPUT、ROWS、IDENTIFIER のいずれかのノード
     *
     * @throws SqlTemplateSyntaxException 構文が誤っている場合
     */
    private function parseFunction(int $line): array
    {
        $name = $this->next();
        if (!in_array($name->value, self::FUNCTIONS, true)) {
            throw new SqlTemplateSyntaxException(
                sprintf('Unknown function "%s". Available functions: %s.', $name->value, implode(', ', self::FUNCTIONS)),
                $name->line,
            );
        }

        $this->expect(TokenType::OpenParen, sprintf('"(" after "%s"', $name->value));

        if ($name->value === 'identifier') {
            return $this->parseIdentifier($line);
        }

        $value = $this->parseOptionTarget($name->value);

        if (array_key_exists($name->value, self::SINGLE_VALUE_OPTIONS)) {
            $this->expect(TokenType::CloseParen, '")"');

            return ['type' => Node::OUTPUT, 'line' => $line, 'value' => $value, 'option' => self::SINGLE_VALUE_OPTIONS[$name->value], 'argument' => null];
        }

        $this->expect(TokenType::Comma, sprintf('"," and the next argument of %s()', $name->value));

        // 引数が2つの関数。FUNCTIONS で確かめた残りは rows だけである
        return match ($name->value) {
            'format' => ['type' => Node::OUTPUT, 'line' => $line, 'value' => $value, 'option' => Node::OPTION_FORMAT, 'argument' => $this->parseFormatArgument()],
            'cast' => ['type' => Node::OUTPUT, 'line' => $line, 'value' => $value, 'option' => Node::OPTION_CAST, 'argument' => $this->parseCastArgument()],
            default => ['type' => Node::ROWS, 'line' => $line, 'value' => $value, 'fields' => $this->parseRowsFields()],
        };
    }

    /**
     * `identifier(` に続く部分を読む。引数は、プロパティや要素の参照のない変数に限る。
     *
     * @param int $line `{{` の行番号
     *
     * @return IdentifierNode IDENTIFIER のノード
     *
     * @throws SqlTemplateSyntaxException 構文が誤っている場合
     */
    private function parseIdentifier(int $line): array
    {
        $variable = $this->expect(TokenType::Variable, 'a variable as the argument of identifier()');
        if ($this->peek()->type === TokenType::Arrow || $this->peek()->type === TokenType::OpenBracket) {
            throw new SqlTemplateSyntaxException(
                'The argument of identifier() must be a variable without property or element access.',
                $variable->line,
            );
        }

        $this->expect(TokenType::CloseParen, '")"');

        return ['type' => Node::IDENTIFIER, 'line' => $line, 'name' => $variable->value];
    }

    /**
     * `format(値,` に続く、書式の引数と `)` を読む。
     *
     * @return string 書式
     *
     * @throws SqlTemplateSyntaxException 構文が誤っている場合
     */
    private function parseFormatArgument(): string
    {
        $format = $this->expect(TokenType::String, 'a format string as the second argument of format()');
        $this->expect(TokenType::CloseParen, '")"');

        return $format->value;
    }

    /**
     * `cast(値,` に続く、変換クラス(`\Foo\Bar::class`)と `)` を読む。
     *
     * @return string 変換クラスの名前(先頭の `\` を除いたもの)
     *
     * @throws SqlTemplateSyntaxException 構文が誤っている場合
     */
    private function parseCastArgument(): string
    {
        $class = $this->expect(TokenType::FullyQualifiedName, 'a fully qualified class name (\Foo\Bar::class) as the second argument of cast()');
        $this->expect(TokenType::DoubleColon, '"::class"');
        $keyword = $this->expect(TokenType::Name, '"::class"');
        if ($keyword->value !== 'class') {
            throw $this->unexpected($keyword, '"::class"');
        }

        $this->expect(TokenType::CloseParen, '")"');

        return $class->value;
    }

    /**
     * `rows(値,` に続く、フィールド名の並びと `)` を読む。
     *
     * @return list<string> フィールド名(重複なし)
     *
     * @throws SqlTemplateSyntaxException 構文が誤っている場合、フィールド名が重複している場合
     */
    private function parseRowsFields(): array
    {
        $fields = [];
        while (true) {
            $field = $this->expect(TokenType::String, 'a field name (string literal) in rows()');
            if (in_array($field->value, $fields, true)) {
                throw new SqlTemplateSyntaxException(sprintf('Duplicate field "%s" in rows().', $field->value), $field->line);
            }

            $fields[] = $field->value;

            if ($this->peek()->type !== TokenType::Comma) {
                break;
            }

            $this->next();
        }

        $this->expect(TokenType::CloseParen, '")"');

        return $fields;
    }

    /**
     * オプションと rows() の最初の引数(値)を読む。
     *
     * オプションの入れ子(`contains(cast(...))`)は、わかりやすいメッセージで構文エラーにする(requirements.md 3.4)。
     *
     * @param string $function 関数の名前(エラーのメッセージに使う)
     *
     * @return Value 読んだ値
     *
     * @throws SqlTemplateSyntaxException 最初の引数が値でない場合
     */
    private function parseOptionTarget(string $function): array
    {
        $token = $this->peek();
        if ($token->type === TokenType::Name && in_array($token->value, self::FUNCTIONS, true)) {
            throw new SqlTemplateSyntaxException(sprintf('Functions cannot be nested: "%s()" inside "%s()".', $token->value, $function), $token->line);
        }

        if ($token->type !== TokenType::Variable) {
            throw $this->unexpected($token, sprintf('a variable as the first argument of %s()', $function));
        }

        return $this->parseValue();
    }

    /**
     * 値(変数と、そのプロパティや要素の参照)を読む。
     *
     * @return Value 読んだ値
     *
     * @throws SqlTemplateSyntaxException 構文が誤っている場合
     */
    private function parseValue(): array
    {
        $variable = $this->expect(TokenType::Variable, 'a variable');
        $path = [];

        while (true) {
            $token = $this->peek();

            if ($token->type === TokenType::Arrow) {
                $this->next();
                $property = $this->expect(TokenType::Name, 'a property name after "->"');
                $path[] = ['access' => Node::ACCESS_PROPERTY, 'key' => $property->value];
                continue;
            }

            if ($token->type === TokenType::OpenBracket) {
                $this->next();
                $key = $this->next();
                if ($key->type === TokenType::String) {
                    $path[] = ['access' => Node::ACCESS_INDEX, 'key' => $key->value];
                } elseif ($key->type === TokenType::Integer) {
                    $path[] = ['access' => Node::ACCESS_INDEX, 'key' => (int) $key->value];
                } else {
                    throw $this->unexpected($key, 'a string or integer literal inside "[...]"');
                }

                $this->expect(TokenType::CloseBracket, '"]"');
                continue;
            }

            return ['name' => $variable->value, 'path' => $path];
        }
    }

    /**
     * `{% if` の後を、`{% endif %}` まで読む。
     *
     * @param int $line `{% if` の行番号
     *
     * @return AnyNode IF のノード
     *
     * @throws SqlTemplateSyntaxException 構文が誤っている場合
     */
    private function parseIf(int $line): array
    {
        $condition = $this->parseCondition();
        $this->expect(TokenType::BlockEnd, '"%}"');

        [$then, $keyword] = $this->parseBody(['else', 'endif'], 'if', $line);
        $this->expect(TokenType::BlockEnd, '"%}"');

        $else = null;
        if ($keyword === 'else') {
            [$else] = $this->parseBody(['endif'], 'if', $line);
            $this->expect(TokenType::BlockEnd, '"%}"');
        }

        return ['type' => Node::IF, 'line' => $line, 'condition' => $condition, 'then' => $then, 'else' => $else];
    }

    /**
     * 条件式を読む。
     *
     * `&&` と `||` を括弧なしで混在させた場合は構文エラーにする(requirements.md 3.2)。
     * 同じ演算子が続く場合は、入れ子にせず1つの AND / OR にまとめる。
     *
     * @return Condition 読んだ条件
     *
     * @throws SqlTemplateSyntaxException 構文が誤っている場合
     */
    private function parseCondition(): array
    {
        $first = $this->parseUnary();

        $operator = $this->peek();
        if ($operator->type !== TokenType::And && $operator->type !== TokenType::Or) {
            return $first;
        }

        $operands = [$first];
        while ($this->peek()->type === TokenType::And || $this->peek()->type === TokenType::Or) {
            $next = $this->next();
            if ($next->type !== $operator->type) {
                throw new SqlTemplateSyntaxException('Mixing "&&" and "||" without parentheses is not allowed. Add parentheses to make the precedence explicit.', $next->line);
            }

            $operands[] = $this->parseUnary();
        }

        return ['type' => $operator->type === TokenType::And ? Node::COND_AND : Node::COND_OR, 'operands' => $operands];
    }

    /**
     * 条件式の、`&&` / `||` で区切られた1つの項を読む(`!`、括弧、bool の判定、null の判定)。
     *
     * @return Condition 読んだ条件
     *
     * @throws SqlTemplateSyntaxException 構文が誤っている場合
     */
    private function parseUnary(): array
    {
        $token = $this->next();

        if ($token->type === TokenType::Not) {
            if ($this->peek()->type !== TokenType::Variable) {
                return ['type' => Node::COND_NOT, 'operand' => $this->parseUnary()];
            }

            $value = $this->parseValue();
            $comparison = $this->peek();
            if ($comparison->type === TokenType::Identical || $comparison->type === TokenType::NotIdentical) {
                throw new SqlTemplateSyntaxException('"!" cannot be applied to a null check without parentheses. Write "!($x === null)" or use "!==".', $comparison->line);
            }

            return ['type' => Node::COND_NOT, 'operand' => ['type' => Node::COND_BOOL, 'value' => $value]];
        }

        if ($token->type === TokenType::OpenParen) {
            $condition = $this->parseCondition();
            $this->expect(TokenType::CloseParen, '")"');

            return $condition;
        }

        if ($token->type === TokenType::Variable) {
            $this->pos--;
            $value = $this->parseValue();

            $comparison = $this->peek();
            if ($comparison->type !== TokenType::Identical && $comparison->type !== TokenType::NotIdentical) {
                return ['type' => Node::COND_BOOL, 'value' => $value];
            }

            $this->next();
            $null = $this->next();
            if ($null->type !== TokenType::Name || $null->value !== 'null') {
                throw new SqlTemplateSyntaxException('Only comparison with null ("=== null" / "!== null") is allowed in conditions.', $null->line);
            }

            return ['type' => Node::COND_IS_NULL, 'value' => $value, 'negated' => $comparison->type === TokenType::NotIdentical];
        }

        if ($token->type === TokenType::Name && $token->value === 'null') {
            throw new SqlTemplateSyntaxException('Write null on the right side of the comparison: "$x === null".', $token->line);
        }

        throw $this->unexpected($token, 'a variable, "!" or "(" in the condition');
    }

    /**
     * `{% match` の後を、`{% endmatch %}` まで読む。
     *
     * @param int $line `{% match` の行番号
     *
     * @return AnyNode MATCH のノード
     *
     * @throws SqlTemplateSyntaxException 構文が誤っている場合
     */
    private function parseMatch(int $line): array
    {
        $subject = $this->parseValue();
        $this->expect(TokenType::BlockEnd, '"%}"');

        $terminators = ['case', 'default', 'endmatch'];

        // {% match %} と最初の分岐の間には、空白しか書けない
        [$leading, $keyword] = $this->parseBody($terminators, 'match', $line);
        foreach ($leading as $node) {
            if ($node['type'] !== Node::TEXT || trim($node['text']) !== '') {
                throw new SqlTemplateSyntaxException('Only whitespace is allowed between {% match %} and the first {% case %} or {% default %}.', $node['line']);
            }
        }

        $arms = [];
        $default = null;
        $seen = [];
        $labelType = null;

        while ($keyword !== 'endmatch') {
            $tagLine = $this->tokens[$this->pos - 1]->line;

            if ($keyword === 'case') {
                $values = $this->parseCaseValues($seen, $labelType);
                $this->expect(TokenType::BlockEnd, '"%}"');
                [$body, $keyword] = $this->parseBody($terminators, 'match', $line);
                $arms[] = ['values' => $values, 'body' => $body];
                continue;
            }

            // default
            if ($default !== null) {
                throw new SqlTemplateSyntaxException('Only one {% default %} is allowed in {% match %}.', $tagLine);
            }

            $this->expect(TokenType::BlockEnd, '"%}"');
            [$default, $keyword] = $this->parseBody($terminators, 'match', $line);
        }

        $this->expect(TokenType::BlockEnd, '"%}"');

        // 分岐のない match は、終了タグがない場合と同じく未完成とみなす(requirements.md 3.4)
        if ($arms === [] && $default === null) {
            throw new SqlTemplateSyntaxException('{% match %} must have at least one {% case %} or {% default %}.', $line);
        }

        return ['type' => Node::MATCH, 'line' => $line, 'subject' => $subject, 'arms' => $arms, 'default' => $default];
    }

    /**
     * `{% case` の後の値のリスト(文字列か整数のリテラルを、カンマで区切ったもの)を読む。
     *
     * 1つの match の中で、文字列と整数のラベルを混ぜた場合は構文エラーにする(requirements.md 3.4)。
     *
     * @param array<string, true> $seen それまでの case に書かれた値(重複の検査に使う。読んだ値を加える)
     * @param ?TokenType $labelType それまでの case に書かれた値の種類(String か Integer。まだなければ null)。最初の値を読んだときに設定する
     *
     * @return list<int|string> 読んだ値
     *
     * @throws SqlTemplateSyntaxException リテラル以外を書いた場合、文字列と整数を混ぜた場合、値が重複した場合
     */
    private function parseCaseValues(array &$seen, ?TokenType &$labelType): array
    {
        $values = [];

        while (true) {
            $token = $this->next();
            if ($token->type !== TokenType::String && $token->type !== TokenType::Integer) {
                throw $this->unexpected($token, 'a string or integer literal in {% case %}');
            }

            $labelType ??= $token->type;
            if ($token->type !== $labelType) {
                throw new SqlTemplateSyntaxException(
                    'Cannot mix string and integer values in the {% case %} labels of one {% match %}. The value is compared with "===", so labels of the other type can never match.',
                    $token->line,
                );
            }

            $value = $token->type === TokenType::Integer ? (int) $token->value : $token->value;

            // ラベルの型はそろっているため、文字列にしたキーで重複を判定できる
            $key = (string) $value;
            if (array_key_exists($key, $seen)) {
                throw new SqlTemplateSyntaxException(sprintf('Duplicate value %s in {%% case %%}.', var_export($value, true)), $token->line);
            }

            $seen[$key] = true;
            $values[] = $value;

            if ($this->peek()->type !== TokenType::Comma) {
                return $values;
            }

            $this->next();
        }
    }

    /**
     * `{% include` の後を読む。
     *
     * @param int $line `{% include` の行番号
     *
     * @return AnyNode INCLUDE のノード
     *
     * @throws SqlTemplateSyntaxException 構文が誤っている場合
     */
    private function parseInclude(int $line): array
    {
        $name = $this->expect(TokenType::Name, 'a fragment name after "include"');
        $arguments = [];

        if ($this->peek()->type === TokenType::OpenParen) {
            $open = $this->next();
            if ($this->peek()->type === TokenType::CloseParen) {
                throw new SqlTemplateSyntaxException(sprintf('Write {%% include %s %%} without parentheses when there are no arguments.', $name->value), $open->line);
            }

            while (true) {
                $argumentName = $this->expect(TokenType::Name, 'an argument name (arguments must be named: "alias: \'u\'")');
                if (array_key_exists($argumentName->value, $arguments)) {
                    throw new SqlTemplateSyntaxException(sprintf('Duplicate argument "%s" in {%% include %s %%}.', $argumentName->value, $name->value), $argumentName->line);
                }

                $this->expect(TokenType::Colon, sprintf('":" after the argument name "%s"', $argumentName->value));
                $arguments[$argumentName->value] = $this->parseIncludeArgument();

                if ($this->peek()->type !== TokenType::Comma) {
                    break;
                }

                $this->next();
            }

            $this->expect(TokenType::CloseParen, '")"');
        }

        $this->expect(TokenType::BlockEnd, '"%}"');

        return ['type' => Node::INCLUDE, 'line' => $line, 'name' => $name->value, 'arguments' => $arguments];
    }

    /**
     * 部品の引数の値(文字列リテラルか、値)を読む。
     *
     * @return LiteralArgument|ValueArgument 読んだ引数
     *
     * @throws SqlTemplateSyntaxException 文字列リテラルでも値でもない場合
     */
    private function parseIncludeArgument(): array
    {
        $token = $this->peek();

        if ($token->type === TokenType::String) {
            $this->next();

            return ['kind' => Node::ARGUMENT_LITERAL, 'literal' => $token->value];
        }

        if ($token->type === TokenType::Variable) {
            return ['kind' => Node::ARGUMENT_VALUE, 'value' => $this->parseValue()];
        }

        throw $this->unexpected($token, 'a string literal or a variable as a fragment argument');
    }

    /**
     * 次のトークンを、読み進めずに返す。
     *
     * @return Token 次のトークン
     */
    private function peek(): Token
    {
        return $this->tokens[$this->pos];
    }

    /**
     * 次のトークンを読み進めて返す。End の位置では、それ以上は進まない。
     *
     * @return Token 読んだトークン
     */
    private function next(): Token
    {
        $token = $this->tokens[$this->pos];
        if ($token->type !== TokenType::End) {
            $this->pos++;
        }

        return $token;
    }

    /**
     * 次のトークンが指定した種類であることを確かめて、読み進める。
     *
     * @param TokenType $type 期待するトークンの種類
     * @param string $description 期待するものの説明(エラーのメッセージに使う)
     *
     * @return Token 読んだトークン
     *
     * @throws SqlTemplateSyntaxException 次のトークンが指定した種類でない場合
     */
    private function expect(TokenType $type, string $description): Token
    {
        $token = $this->peek();
        if ($token->type !== $type) {
            throw $this->unexpected($token, $description);
        }

        return $this->next();
    }

    /**
     * 期待と異なるトークンが現れたことを表す例外を作る。
     *
     * @param Token $found 現れたトークン
     * @param string $expected 期待したものの説明
     *
     * @return SqlTemplateSyntaxException 作った例外
     */
    private function unexpected(Token $found, string $expected): SqlTemplateSyntaxException
    {
        $description = match ($found->type) {
            TokenType::End => 'end of template',
            TokenType::Text => 'SQL text',
            TokenType::String => sprintf("'%s'", $found->value),
            TokenType::Variable => '$' . $found->value,
            TokenType::FullyQualifiedName => '\\' . $found->value,
            TokenType::SqlType => sprintf('"<%s>"', $found->value),
            default => sprintf('"%s"', $found->value),
        };

        return new SqlTemplateSyntaxException(sprintf('Expected %s, but found %s.', $expected, $description), $found->line);
    }

    /**
     * 開くタグとして使えないキーワードが現れたことを表す例外を作る。
     *
     * @param Token $keyword 現れたキーワード
     * @param list<string> $terminators その位置で終わりを示すキーワード(空なら最上位)
     *
     * @return SqlTemplateSyntaxException 作った例外
     */
    private function unexpectedTag(Token $keyword, array $terminators): SqlTemplateSyntaxException
    {
        $known = ['else', 'endif', 'case', 'default', 'endmatch'];
        if (!in_array($keyword->value, $known, true)) {
            return new SqlTemplateSyntaxException(sprintf('Unknown tag {%% %s %%}.', $keyword->value), $keyword->line);
        }

        if ($terminators === []) {
            return new SqlTemplateSyntaxException(sprintf('Unexpected {%% %s %%} without a matching opening tag.', $keyword->value), $keyword->line);
        }

        return new SqlTemplateSyntaxException(sprintf('Unexpected {%% %s %%}. Expected %s.', $keyword->value, self::describeTags($terminators)), $keyword->line);
    }

    /**
     * キーワードのリストを、エラーのメッセージ用の文字列にする。
     *
     * @param list<string> $keywords キーワードのリスト
     *
     * @return string `{% else %} or {% endif %}` の形の文字列
     */
    private static function describeTags(array $keywords): string
    {
        return implode(' or ', array_map(static fn(string $keyword): string => sprintf('{%% %s %%}', $keyword), $keywords));
    }
}
