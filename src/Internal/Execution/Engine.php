<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Execution;

use ExplicitSql\Internal\Binding\Binder;
use ExplicitSql\Internal\Hydration\Hydrator;
use ExplicitSql\Internal\Template\Expander;
use ExplicitSql\Internal\Template\FragmentResolver;
use ExplicitSql\Internal\Template\TemplateParser;

/**
 * キャッシュを持つ部品をまとめたもの。プロセスで1つのインスタンスを共有する(design.md 4.6)。
 *
 * DAO は取得するたびに作り直すため、SqlExecutor のインスタンスごとにキャッシュを持つと効かない。
 * キャッシュの内容は入力(テンプレートの文字列、クラスの定義)だけで決まるため、共有しても結果は変わらない。
 *
 * @internal
 */
final readonly class Engine
{
    /** テンプレートの解析(①〜③)と、そのキャッシュ */
    public TemplateParser $parser;

    /** 部品の解決(④) */
    public FragmentResolver $resolver;

    /** 展開(⑤) */
    public Expander $expander;

    /** バインド値への変換 */
    public Binder $binder;

    /** 結果の変換 */
    public Hydrator $hydrator;

    /** DAO の接続名の読み取りと、そのキャッシュ */
    public DaoConnections $connections;

    /**
     * 部品を作る。データクラスの計画のキャッシュは、Binder と Hydrator で共有する(design.md 4.5)。
     */
    public function __construct()
    {
        $this->parser = new TemplateParser();
        $this->resolver = new FragmentResolver($this->parser);
        $this->expander = new Expander();
        $plans = new \ExplicitSql\Internal\Hydration\PlanBuilder();
        $this->binder = new Binder($plans);
        $this->hydrator = new Hydrator($plans);
        $this->connections = new DaoConnections();
    }

    /**
     * プロセスで共有するインスタンスを返す。
     *
     * @return self 共有するインスタンス(最初に呼んだときに作る)
     */
    public static function shared(): self
    {
        /** @var ?self $shared */
        static $shared = null;

        return $shared ??= new self();
    }
}
