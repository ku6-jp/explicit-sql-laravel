<?php

declare(strict_types=1);

// Explicit SQL の設定(requirements.md 3.3、design.md 6.1)
return [
    // 自動実装の DAO(#[AutoImplement])を探すディレクトリ。サブディレクトリも走査する。既定値はなし
    'scan_directories' => [
        // app_path('Dao'),
    ],

    // 生成物の置き場所
    'generated' => [
        // 走査結果。このファイルがあれば、起動時に走査せずに使う(php artisan explicit-sql:cache で作る)
        'manifest' => base_path('bootstrap/cache/explicit-sql.php'),

        // php artisan explicit-sql:cache で生成したクラス
        'classes' => base_path('bootstrap/cache/explicit-sql'),

        // 走査結果がない場合(開発環境)に、起動時に生成するものの置き場所
        'development' => storage_path('framework/explicit-sql'),
    ],
];
