<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * DB から読み込んだ日時の文字列の解析(requirements.md 4.2「日時」)。日時のクラスと brick/date-time の型で共通に使う。
 *
 * 書式を指定しない場合は、ドライバごとに「その DB が出力しうる書式」だけを受け入れる。
 * JSON の中の値(ドライバ名が Context::JSON_DRIVER)では、日付と時刻の区切りに `T` も、オフセットに `Z` / `+09` / `+09:00` も受け入れる。
 * どの場合も、存在しない日付や時刻(`2026-02-30` など)は、createFromFormat() が残す警告を見て例外にする。
 * 小数秒とオフセットの有無は、正規表現を使わずに文字で見分ける(design.md 4.4 の計測)。
 *
 * @internal
 */
final class DatabaseDateTime
{
    /** 書式を指定しない場合の、ドライバごとの小数秒の最大の桁数 */
    private const array MAX_FRACTION_DIGITS = ['pgsql' => 6, 'mysql' => 6, 'mariadb' => 6, 'sqlsrv' => 7, 'sqlite' => 6, Context::JSON_DRIVER => 7];

    /** 日時の書式の文字のうち、タイムゾーンやオフセットを読むもの(読んだ場合は、アプリケーションのタイムゾーンに変換する) */
    private const string TIMEZONE_CHARACTERS = 'eOPpTUZ';

    /** 数字 */
    private const string DIGITS = '0123456789';

    /**
     * 日付と時刻の値を解析する(`Y-m-d H:i:s` に、ドライバごとの小数秒とオフセットを任意で付けた形)。
     *
     * オフセットのある値は、アプリケーションのタイムゾーンに変換する。
     * 返す日時の小数秒は6桁まで(SQL Server の7桁目は切り捨てる)。7桁目までの値は、ナノ秒として別に返す。
     *
     * @param mixed $value DB の値
     * @param Context $context 接続ごとの情報
     *
     * @return array{\DateTimeImmutable, int} アプリケーションのタイムゾーンの日時と、小数秒(ナノ秒)
     *
     * @throws ConversionFailure 受け入れない書式や、存在しない日時の場合
     */
    public static function parseDateTime(mixed $value, Context $context): array
    {
        if (!is_string($value)) {
            throw self::notString($value);
        }

        $original = $value;
        // JSON の中では、日付と時刻の区切りの T も受け入れる(PostgreSQL や SQL Server が出力する)
        if ($context->driver === Context::JSON_DRIVER && ($value[10] ?? '') === 'T') {
            $value[10] = ' ';
        }

        // 小数秒もオフセットもない、最もよくある値は、そのまま固定の書式で読む
        if (strlen($value) === 19 && self::hasDateTimeSeparators($value)) {
            return [self::create('!Y-m-d H:i:s', $value, $original, $context->timezone), 0];
        }

        if (strlen($value) === 10 && self::hasDateSeparators($value)) {
            throw new ConversionFailure(sprintf(
                '%s is a date without a time. Use Brick\DateTime\LocalDate for a date column, or specify #[Format(\'Y-m-d\')].',
                ConversionFailure::describe($original),
            ));
        }

        if (strlen($value) <= 19 || !self::hasDateTimeSeparators($value)) {
            throw self::invalid($original);
        }

        $maxDigits = self::maxFractionDigits($context);
        [$fraction, $position] = self::fraction($value, 19, $maxDigits, $context->driver === 'pgsql', $original);
        $offsetFormat = self::offsetFormat($value, $position, $context->driver, $original);

        $format = '!Y-m-d H:i:s' . ($fraction === '' ? '' : '.u') . $offsetFormat;
        // createFromFormat() の u は6桁までなので、SQL Server の7桁目は切り捨てる(requirements.md 4.2)
        $text = substr($value, 0, 19) . ($fraction === '' ? '' : '.' . substr($fraction, 0, 6)) . substr($value, $position);
        $dateTime = self::create($format, $text, $original, $context->timezone);

        return [$offsetFormat === '' ? $dateTime : $dateTime->setTimezone($context->timezone), self::nano($fraction)];
    }

    /**
     * 時刻だけの値を解析する(`H:i:s` に、ドライバごとの小数秒を任意で付けた形。オフセットは受け入れない)。
     *
     * @param mixed $value DB の値
     * @param Context $context 接続ごとの情報
     *
     * @return array{\DateTimeImmutable, int} 1970-01-01 のその時刻の日時と、小数秒(ナノ秒)
     *
     * @throws ConversionFailure 受け入れない書式や、存在しない時刻の場合
     */
    public static function parseTime(mixed $value, Context $context): array
    {
        if (!is_string($value)) {
            throw self::notString($value);
        }

        if (strlen($value) < 8 || $value[2] !== ':' || $value[5] !== ':') {
            throw self::invalid($value);
        }

        if (strlen($value) === 8) {
            return [self::create('!H:i:s', $value, $value, $context->timezone), 0];
        }

        [$fraction, $position] = self::fraction($value, 8, self::maxFractionDigits($context), $context->driver === 'pgsql', $value);
        if ($position !== strlen($value)) {
            throw self::invalid($value);
        }

        $text = substr($value, 0, 8) . ($fraction === '' ? '' : '.' . substr($fraction, 0, 6));

        return [self::create($fraction === '' ? '!H:i:s' : '!H:i:s.u', $text, $value, $context->timezone), self::nano($fraction)];
    }

    /**
     * 日付だけの値を解析する(`Y-m-d`)。
     *
     * @param mixed $value DB の値
     * @param Context $context 接続ごとの情報
     *
     * @return \DateTimeImmutable アプリケーションのタイムゾーンの、その日の 0 時の日時
     *
     * @throws ConversionFailure 受け入れない書式や、存在しない日付の場合
     */
    public static function parseDate(mixed $value, Context $context): \DateTimeImmutable
    {
        if (!is_string($value)) {
            throw self::notString($value);
        }

        if (strlen($value) !== 10 || !self::hasDateSeparators($value)) {
            throw self::invalid($value);
        }

        return self::create('!Y-m-d', $value, $value, $context->timezone);
    }

    /**
     * 指定した書式で値を解析する(`#[Format]`)。その書式だけを受け入れる。
     *
     * 書式がタイムゾーンやオフセットを読む場合は、アプリケーションのタイムゾーンに変換する。
     *
     * @param mixed $value DB の値
     * @param string $format PHP の日時の書式
     * @param bool $hasTimezone 書式がタイムゾーンやオフセットを読むかどうか(hasTimezone() の結果)
     * @param Context $context 接続ごとの情報
     *
     * @return \DateTimeImmutable アプリケーションのタイムゾーンの日時
     *
     * @throws ConversionFailure 書式に合わない値や、存在しない日時の場合
     */
    public static function parseWithFormat(mixed $value, string $format, bool $hasTimezone, Context $context): \DateTimeImmutable
    {
        if (!is_string($value)) {
            throw self::notString($value);
        }

        $dateTime = self::create('!' . $format, $value, $value, $context->timezone, $format);

        return $hasTimezone ? $dateTime->setTimezone($context->timezone) : $dateTime;
    }

    /**
     * 書式が、タイムゾーンやオフセットを読む文字を含むかどうかを調べる。`\` でエスケープした文字は除く。
     *
     * @param string $format PHP の日時の書式
     *
     * @return bool 含めば true
     */
    public static function hasTimezone(string $format): bool
    {
        $length = strlen($format);
        for ($i = 0; $i < $length; $i++) {
            if ($format[$i] === '\\') {
                $i++;
                continue;
            }

            if (str_contains(self::TIMEZONE_CHARACTERS, $format[$i])) {
                return true;
            }
        }

        return false;
    }

    /**
     * 日時を、年、月、日、時、分、秒、マイクロ秒の整数に分ける。
     *
     * @param \DateTimeImmutable $dateTime 分ける日時
     *
     * @return list<int> 年、月、日、時、分、秒、マイクロ秒
     */
    public static function components(\DateTimeImmutable $dateTime): array
    {
        return array_map(intval(...), explode(' ', $dateTime->format('Y n j G i s u')));
    }

    /**
     * 書式を指定しない場合の、ドライバの小数秒の最大の桁数を返す。
     *
     * @param Context $context 接続ごとの情報
     *
     * @return int 小数秒の最大の桁数
     *
     * @throws ConversionFailure ライブラリが書式を定義していないドライバの場合(requirements.md 4.2)
     */
    private static function maxFractionDigits(Context $context): int
    {
        return (
            self::MAX_FRACTION_DIGITS[$context->driver] ?? throw new ConversionFailure(sprintf(
                'Reading date and time values is not supported for the database driver "%s". Specify #[Format] for the property.',
                $context->driver,
            ))
        );
    }

    /**
     * 小数秒の部分を読む。
     *
     * @param string $value 値
     * @param int $position 小数点がありうる位置
     * @param int $maxDigits 小数秒の最大の桁数
     * @param bool $trimmed 末尾の 0 を省く DB かどうか(PostgreSQL。末尾が 0 の小数秒は受け入れない)
     * @param string $original DB の値(エラーのメッセージに使う)
     *
     * @return array{string, int} 小数秒の数字(なければ空文字列)と、小数秒の次の位置
     *
     * @throws ConversionFailure 小数秒の形が規則に合わない場合
     */
    private static function fraction(string $value, int $position, int $maxDigits, bool $trimmed, string $original): array
    {
        if (($value[$position] ?? '') !== '.') {
            return ['', $position];
        }

        $digits = strspn($value, self::DIGITS, $position + 1);
        if ($digits === 0 || $digits > $maxDigits || $trimmed && $value[$position + $digits] === '0') {
            throw self::invalid($original);
        }

        return [substr($value, $position + 1, $digits), $position + 1 + $digits];
    }

    /**
     * オフセットの部分の形を確かめ、それを読む書式を返す。
     *
     * PostgreSQL は空白なしで `+09` / `+05:30`、SQL Server は空白を挟んで `+09:00` の形とする。
     * JSON の中では、空白なしで `Z` / `+09` / `+09:00` の形とする。それ以外のドライバは受け入れない。
     *
     * @param string $value 値
     * @param int $position オフセットがありうる位置
     * @param string $driver ドライバ名
     * @param string $original DB の値(エラーのメッセージに使う)
     *
     * @return string オフセットを読む書式(オフセットがなければ空文字列)
     *
     * @throws ConversionFailure オフセットの形が規則に合わない場合
     */
    private static function offsetFormat(string $value, int $position, string $driver, string $original): string
    {
        $rest = strlen($value) - $position;
        if ($rest === 0) {
            return '';
        }

        $hours = ($rest === 3 || $rest === 6 && $value[$position + 3] === ':') && self::isSign($value[$position]);
        $valid = match ($driver) {
            'pgsql' => $hours,
            'sqlsrv' => $rest === 7 && $value[$position] === ' ' && self::isSign($value[$position + 1]) && $value[$position + 4] === ':',
            // createFromFormat() の P は、Z も +00:00 として読む(2026-12-19、PHP 8.6.0 で確認)
            Context::JSON_DRIVER => $hours || $rest === 1 && $value[$position] === 'Z',
            default => false,
        };
        if (!$valid) {
            throw self::invalid($original);
        }

        return $driver === 'sqlsrv' ? ' P' : 'P';
    }

    /**
     * 先頭が `Y-m-d H:i:s` の区切り文字の並びになっているかを調べる(createFromFormat() は月や日の1桁も受け入れるため、位置を確かめる)。
     *
     * @param string $value 値(19文字以上)
     *
     * @return bool 区切り文字が決まった位置にあれば true
     */
    private static function hasDateTimeSeparators(string $value): bool
    {
        return self::hasDateSeparators($value) && $value[10] === ' ' && $value[13] === ':' && $value[16] === ':';
    }

    /**
     * 先頭が `Y-m-d` の区切り文字の並びになっているかを調べる。
     *
     * @param string $value 値(10文字以上)
     *
     * @return bool 区切り文字が決まった位置にあれば true
     */
    private static function hasDateSeparators(string $value): bool
    {
        return $value[4] === '-' && $value[7] === '-';
    }

    /**
     * 符号の文字かどうかを調べる。
     *
     * @param string $character 文字
     *
     * @return bool `+` か `-` なら true
     */
    private static function isSign(string $character): bool
    {
        return $character === '+' || $character === '-';
    }

    /**
     * 小数秒の数字を、ナノ秒の整数にする。
     *
     * @param string $fraction 小数秒の数字(1〜9桁。なければ空文字列)
     *
     * @return int ナノ秒
     */
    private static function nano(string $fraction): int
    {
        return $fraction === '' ? 0 : (int) str_pad($fraction, 9, '0');
    }

    /**
     * createFromFormat() で解析し、警告や誤りがあれば例外にする。
     *
     * @param string $format 書式
     * @param string $text 解析する文字列
     * @param string $original DB の値(エラーのメッセージに使う)
     * @param \DateTimeZone $timezone オフセットのない値を解釈するタイムゾーン
     * @param ?string $userFormat 利用者が指定した書式(エラーのメッセージに使う)。指定していなければ null
     *
     * @return \DateTimeImmutable 解析した日時
     *
     * @throws ConversionFailure 書式に合わない値や、存在しない日時の場合
     */
    private static function create(string $format, string $text, string $original, \DateTimeZone $timezone, ?string $userFormat = null): \DateTimeImmutable
    {
        $dateTime = \DateTimeImmutable::createFromFormat($format, $text, $timezone);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($dateTime === false || $errors !== false) {
            throw $userFormat === null
                ? self::invalid($original)
                : new ConversionFailure(sprintf("%s does not match the format '%s' or is not a valid date and time.", ConversionFailure::describe($original), $userFormat));
        }

        return $dateTime;
    }

    /**
     * 受け入れない書式の値の例外を作る。
     *
     * @param string $value 値
     *
     * @return ConversionFailure 例外
     */
    private static function invalid(string $value): ConversionFailure
    {
        return new ConversionFailure(sprintf('%s is not a valid date and time in the format returned by the database.', ConversionFailure::describe($value)));
    }

    /**
     * 文字列でない値の例外を作る。
     *
     * @param mixed $value 値
     *
     * @return ConversionFailure 例外
     */
    private static function notString(mixed $value): ConversionFailure
    {
        return new ConversionFailure(sprintf('%s cannot be converted to a date and time: it is not a string.', ConversionFailure::describe($value)));
    }
}
