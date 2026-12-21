<?php

declare(strict_types=1);

namespace ExplicitSql\Attributes;

/**
 * プロパティを、結果のマッピングから除外する(requirements.md 4.2「継承、トレイト、プロパティフック」)。
 *
 * 除外したプロパティには、ライブラリは何もしない。宣言時のデフォルト値があればそれが適用され、なければ未初期化のままとなる。
 * 処理中の一時的な保存領域などのための、非推奨の逃げ道である。
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Ignore {}
