<?php

namespace Cronitor\Laravel\Support;

use Throwable;

/**
 * The text of an SQL statement for a breadcrumb.
 */
final class SqlText
{
    private const FILTERED = '[Filtered]';
    private const MAX_QUOTED_NAME_BYTES = 256;
    private const DIGITS = '0123456789';
    private const NAME_START = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_';
    private const WORD = self::NAME_START . self::DIGITS;
    private const NAME = self::WORD . '$';
    private const TOKEN_START = "'\"`$" . self::WORD;

    /**
     * Replaces the string and numeric literals of an SQL text with "?". Names, keywords and
     * placeholders stay. A string in double quotes stays only when it reads like a name. When a string
     * in single quotes has a backslash before a quote, MySQL ends it in another place than PostgreSQL
     * and SQLite; the text then stops after that literal.
     *
     * With $maxBytes the text is cut to that length first, so a long statement costs no more than a
     * short one. The text is read once from left to right with strspn(), strcspn() and strpos(): the time is
     * linear in its length and no regular expression limit applies.
     */
    public static function maskLiterals(string $sql, ?int $maxBytes = null): string
    {
        try {
            if ($sql === '') {
                return '';
            }
            if ($maxBytes !== null && strlen($sql) > $maxBytes) {
                // cut between two characters: a literal that the cut goes through is replaced as a whole
                $sql = function_exists('mb_strcut')
                    ? mb_strcut($sql, 0, max(0, $maxBytes), 'UTF-8')
                    : substr($sql, 0, max(0, $maxBytes));
            }
            if (preg_match('//u', $sql) !== 1) {
                return self::FILTERED;
            }

            $out = '';
            $pos = 0;
            $length = strlen($sql);
            while ($pos < $length) {
                $run = strcspn($sql, self::TOKEN_START, $pos);
                if ($run > 0) {
                    $out .= substr($sql, $pos, $run);
                    $pos += $run;
                    continue;
                }

                $char = $sql[$pos];
                if (strpos(self::NAME_START, $char) !== false) {
                    $run = strspn($sql, self::NAME, $pos);
                    $out .= substr($sql, $pos, $run);
                    $pos += $run;
                } elseif (strpos(self::DIGITS, $char) !== false) {
                    $out .= '?';
                    $pos = self::numberEnd($sql, $pos);
                } elseif ($char === '`') {
                    $end = strpos($sql, '`', $pos + 1);
                    $end = $end === false ? $length : $end + 1;
                    $out .= substr($sql, $pos, $end - $pos);
                    $pos = $end;
                } elseif ($char === '"') {
                    $end = self::quotedEnd($sql, $pos, '"');
                    $token = substr($sql, $pos, $end - $pos);
                    $out .= self::isQuotedName($token) ? $token : '?';
                    $pos = $end;
                } elseif ($char === "'") {
                    $out .= '?';
                    $end = self::quotedEnd($sql, $pos, "'");
                    if ($end !== self::backslashStringEnd($sql, $pos)) {
                        break;
                    }
                    $pos = $end;
                } else {
                    // "$": a placeholder ($1), a dollar-quoted string ($$...$$, $tag$...$tag$) or the sign itself
                    $digits = strspn($sql, self::DIGITS, $pos + 1);
                    if ($digits > 0) {
                        $out .= substr($sql, $pos, 1 + $digits);
                        $pos += 1 + $digits;
                        continue;
                    }
                    $tagLength = 0;
                    if ($pos + 1 < $length && strpos(self::NAME_START, $sql[$pos + 1]) !== false) {
                        $tagLength = strspn($sql, self::WORD, $pos + 1);
                    }
                    if ($pos + 1 + $tagLength < $length && $sql[$pos + 1 + $tagLength] === '$') {
                        $tag = substr($sql, $pos, $tagLength + 2);
                        $out .= '?';
                        $close = strpos($sql, $tag, $pos + strlen($tag));
                        if ($close === false) {
                            break;
                        }
                        $pos = $close + strlen($tag);
                        continue;
                    }
                    $out .= '$';
                    $pos += 1;
                }
            }

            return $out;
        } catch (Throwable) {
            return self::FILTERED;
        }
    }

    /**
     * The end of a number that starts at $pos: digits, a fraction, an exponent, and the letters that
     * stand right after it (0xFF, 10px).
     */
    private static function numberEnd(string $sql, int $pos): int
    {
        $length = strlen($sql);
        $pos += strspn($sql, self::DIGITS, $pos);
        if ($pos + 1 < $length && $sql[$pos] === '.') {
            $fraction = strspn($sql, self::DIGITS, $pos + 1);
            if ($fraction > 0) {
                $pos += 1 + $fraction;
            }
        }
        if ($pos + 1 < $length && ($sql[$pos] === 'e' || $sql[$pos] === 'E')) {
            $exponent = $pos + 1;
            if ($sql[$exponent] === '+' || $sql[$exponent] === '-') {
                $exponent += 1;
            }
            $digits = strspn($sql, self::DIGITS, $exponent);
            if ($digits > 0) {
                $pos = $exponent + $digits;
            }
        }

        return $pos + strspn($sql, self::WORD, $pos);
    }

    /**
     * The end of the quoted token that starts at $pos, where a doubled quote stands for a quote inside
     * the token. A token that is not closed ends with the text.
     */
    private static function quotedEnd(string $sql, int $pos, string $quote): int
    {
        $length = strlen($sql);
        $next = $pos + 1;
        while ($next < $length) {
            $found = strpos($sql, $quote, $next);
            if ($found === false) {
                return $length;
            }
            if ($found + 1 < $length && $sql[$found + 1] === $quote) {
                $next = $found + 2;
                continue;
            }

            return $found + 1;
        }

        return $length;
    }

    /**
     * The end of the string that starts at $pos when a backslash takes the next character with it,
     * as MySQL reads it.
     */
    private static function backslashStringEnd(string $sql, int $pos): int
    {
        $length = strlen($sql);
        $next = $pos + 1;
        while ($next < $length) {
            $next += strcspn($sql, "'\\", $next);
            if ($next >= $length) {
                break;
            }
            if ($sql[$next] === '\\') {
                $next += 2;
                continue;
            }
            if ($next + 1 < $length && $sql[$next + 1] === "'") {
                $next += 2;
                continue;
            }

            return $next + 1;
        }

        return $length;
    }

    /**
     * True for "name": letters, digits, "_" and "$" in double quotes, not starting with a digit.
     */
    private static function isQuotedName(string $token): bool
    {
        return strlen($token) <= self::MAX_QUOTED_NAME_BYTES
            && preg_match('/\A"[\p{L}_][\p{L}\p{N}_$]*"\z/u', $token) === 1;
    }
}
