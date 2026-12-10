<?php

namespace Cronitor;

/**
 * Removes secrets, and on request e-mail and IP addresses, from free text: log lines, exception
 * messages and the message of a ping. Each pattern can start only at the first character of a run
 * or at a fixed word, so the time to read a text grows with its length and not faster. The patterns
 * read bytes and use only ASCII, so a text with bytes that are not valid UTF-8 is read as well.
 */
class TextScrubber
{
    const FILTERED = '[Filtered]';

    /**
     * Names that mark a secret when they are any part of a key: "db_password", "X-Api-Key".
     */
    const SECRET_NAME_REGEX = '/passw(?:or)?d|secret|token|api[_-]?key|credential|session|csrf|xsrf|cookie|private[_-]?key|access[_-]?key|bearer|signature|authorization|pass(?:phrase|code|key)|auth[_-]?key|credit[_-]?card|card[_-]?number/i';

    /**
     * Short names that mark a secret only as a complete part of a key: "pin" and "user_pin", not "pinned".
     */
    const SECRET_PART_REGEX = '/(?:^|[^a-z0-9])(?:auth|pass|pwd|pw|jwt|dsn|cvv|cvc|ssn|pin|otp|sid)(?:$|[^a-z0-9])/i';

    /**
     * Names that mark a secret only as a parameter of a query string: the "code" of an OAuth callback.
     */
    const QUERY_NAME_REGEX = '/^(?:code|otp|pin|ssn)$/i';

    const USERINFO_REGEX = '~://[^\s/@"\'<>]++@~';
    const SCHEME_REGEX = '~\b(Bearer|Basic)([ \t]++)([A-Za-z0-9._\~+/=\-]{8,})~i';
    const WORD_REGEX = '~^[A-Za-z]?[a-z]+$~';
    const KEY_REGEX = '~(?<![A-Za-z0-9_.\-])([A-Za-z0-9_.\-]{2,64})["\']?\]?[ \t]{0,2}(?:=>|=|:)[ \t]{0,2}~';
    const VALUE_REGEX = '~\G(?:"(?:[^"\\\\\r\n]++|\\\\.)*+"?|\'(?:[^\'\\\\\r\n]++|\\\\.)*+\'?|(?:(?:Bearer|Basic|Token)[ \t]++)?(?:\[Filtered\]|[^\s&,;)\]}"\'<>]++))~s';
    const CARD_REGEX = '~(?<!\d)(?:\d[ \-]?){12,18}\d(?!\d)~';

    const EMAIL_REGEX = '~(?<![A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]++@[A-Za-z0-9\-]++(?:\.[A-Za-z0-9\-]++)++~';
    const IPV4_REGEX = '~(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?!\w|\.\d)~';
    const IPV6_FULL_REGEX = '~(?<![\w:.])(?:[0-9A-Fa-f]{1,4}:){7}[0-9A-Fa-f]{1,4}(?![\w:])~';
    const IPV6_SHORT_REGEX = '~(?<![\w:.])(?:[0-9A-Fa-f]{1,4}(?::[0-9A-Fa-f]{1,4}){0,6})?::(?:[0-9A-Fa-f]{1,4}(?::[0-9A-Fa-f]{1,4}){0,6})?(?![\w:])~';

    /**
     * The text without secrets: the user and password of a URL, a "Bearer" or "Basic" value, the
     * value after a name such as "password=", "api_key:" or "?token=", and card numbers. It does
     * not remove e-mail or IP addresses.
     *
     * @param mixed $text
     * @return mixed a string for a string; any other value is returned as it is
     */
    public static function secrets($text)
    {
        if (!is_string($text) || $text === '') {
            return $text;
        }
        try {
            $text = self::replace(self::USERINFO_REGEX, '://' . self::FILTERED . '@', $text);
            $text = self::replaceCallback(self::SCHEME_REGEX, function (array $m) {
                return preg_match(self::WORD_REGEX, $m[3]) === 1 ? $m[0] : $m[1] . $m[2] . self::FILTERED;
            }, $text);
            $text = self::namedValues($text);
            return self::replaceCallback(self::CARD_REGEX, function (array $m) {
                return self::isCardNumber($m[0]) ? self::FILTERED : $m[0];
            }, $text);
        } catch (\Throwable $e) {
            return self::FILTERED;
        }
    }

    /**
     * The text without e-mail addresses and without IPv4 and IPv6 addresses. The short form of an
     * IPv6 address (with "::") is replaced when one of its groups has a digit or when it has three
     * groups or more, so a name such as Dead::Beef stays.
     *
     * @param mixed $text
     * @return mixed a string for a string; any other value is returned as it is
     */
    public static function addresses($text)
    {
        if (!is_string($text) || $text === '') {
            return $text;
        }
        try {
            if (strpos($text, '@') !== false) {
                $text = self::replace(self::EMAIL_REGEX, self::FILTERED, $text);
            }
            if (strpos($text, '.') !== false) {
                $text = self::replace(self::IPV4_REGEX, self::FILTERED, $text);
            }
            if (strpos($text, ':') === false) {
                return $text;
            }
            $text = self::replace(self::IPV6_FULL_REGEX, self::FILTERED, $text);
            return self::replaceCallback(self::IPV6_SHORT_REGEX, function (array $m) {
                $groups = array_values(array_filter(explode(':', $m[0]), 'strlen'));
                foreach ($groups as $group) {
                    if (strpbrk($group, '0123456789') !== false) {
                        return self::FILTERED;
                    }
                }
                return count($groups) >= 3 ? self::FILTERED : $m[0];
            }, $text);
        } catch (\Throwable $e) {
            return self::FILTERED;
        }
    }

    /**
     * The text of a log line as it is sent: without secrets, and without e-mail and IP addresses
     * unless the application set sendDefaultPii.
     *
     * @param mixed $text
     * @param bool $sendDefaultPii
     * @return mixed
     */
    public static function logText($text, $sendDefaultPii)
    {
        $text = self::secrets($text);
        return $sendDefaultPii ? $text : self::addresses($text);
    }

    /**
     * True when the name before a "=" or ":" in free text says that the value is a secret.
     *
     * @param string $name
     * @param bool $inQuery the name is a parameter of a query string
     * @return bool
     */
    public static function isSecretName($name, $inQuery = false)
    {
        if (!is_string($name) || $name === '') {
            return false;
        }
        if (preg_match(self::SECRET_NAME_REGEX, $name) === 1) {
            return true;
        }
        if ($inQuery && preg_match(self::QUERY_NAME_REGEX, $name) === 1) {
            return true;
        }
        // "userPin" has the part "pin"; "PIN" is one part.
        $parts = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name);
        return preg_match(self::SECRET_PART_REGEX, is_string($parts) ? $parts : $name) === 1;
    }

    private static function namedValues($text)
    {
        $out = '';
        $pos = 0;
        $length = strlen($text);
        while ($pos < $length) {
            $found = preg_match(self::KEY_REGEX, $text, $m, PREG_OFFSET_CAPTURE, $pos);
            if ($found === false) {
                throw new \RuntimeException('pattern failed');
            }
            if ($found === 0) {
                break;
            }
            $start = $m[0][1];
            $valueStart = $start + strlen($m[0][0]);
            $inQuery = $start > 0 && ($text[$start - 1] === '?' || $text[$start - 1] === '&');
            $out .= substr($text, $pos, $valueStart - $pos);
            $pos = $valueStart;
            if (!self::isSecretName($m[1][0], $inQuery)) {
                continue;
            }
            $found = preg_match(self::VALUE_REGEX, $text, $value, 0, $valueStart);
            if ($found === false) {
                throw new \RuntimeException('pattern failed');
            }
            if ($found === 0 || $value[0] === '') {
                continue;
            }
            $out .= self::maskedValue($value[0]);
            $pos = $valueStart + strlen($value[0]);
        }
        return $out . substr($text, $pos);
    }

    /**
     * The placeholder for a value, inside the quotes of the value when it had quotes.
     */
    private static function maskedValue($value)
    {
        $quote = $value[0];
        if ($quote !== '"' && $quote !== "'") {
            return self::FILTERED;
        }
        $closed = strlen($value) > 1 && substr($value, -1) === $quote;
        return $quote . self::FILTERED . ($closed ? $quote : '');
    }

    private static function isCardNumber($candidate)
    {
        $digits = preg_replace('/\D/', '', $candidate);
        $length = strlen($digits);
        if ($length < 13 || $length > 19) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < $length; $i++) {
            $digit = (int) $digits[$length - 1 - $i];
            if ($i % 2 === 1) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
        }
        return $sum % 10 === 0 && trim($digits, '0') !== '';
    }

    private static function replace($pattern, $replacement, $text)
    {
        $result = preg_replace($pattern, $replacement, $text);
        if (!is_string($result)) {
            throw new \RuntimeException('pattern failed');
        }
        return $result;
    }

    private static function replaceCallback($pattern, callable $callback, $text)
    {
        $result = preg_replace_callback($pattern, $callback, $text);
        if (!is_string($result)) {
            throw new \RuntimeException('pattern failed');
        }
        return $result;
    }
}
