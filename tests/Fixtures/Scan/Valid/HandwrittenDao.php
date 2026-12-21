<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Fixtures\Scan\Valid;

/**
 * 走査するディレクトリにある、手書きだけの DAO(`#[AutoImplement]` がないため、自動実装の対象にならない)。
 */
final class HandwrittenDao extends \ExplicitSql\Dao {}
