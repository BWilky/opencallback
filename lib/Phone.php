<?php
namespace FreePBX\modules\Opencallback;

/**
 * Phone numbers: turning what a caller ID or a keypad gives us into +country form for texts, and
 * checking numbers against Asterisk-style dial patterns.
 */
class Phone
{
    /**
     * country => [calling code, national trunk prefix, international prefix, shortest and longest
     * national number]. Enough to tell a full number from an internal extension; it is not a
     * numbering-plan check.
     */
    private static $countries = [
        'US' => ['1', '', '011', 10, 10], 'CA' => ['1', '', '011', 10, 10],
        'GB' => ['44', '0', '00', 9, 10], 'IE' => ['353', '0', '00', 7, 10],
        'AU' => ['61', '0', '0011', 9, 9], 'NZ' => ['64', '0', '00', 8, 10],
        'DE' => ['49', '0', '00', 6, 12], 'FR' => ['33', '0', '00', 9, 9],
        'ES' => ['34', '', '00', 9, 9], 'IT' => ['39', '', '00', 6, 11],
        'NL' => ['31', '0', '00', 9, 9], 'BE' => ['32', '0', '00', 8, 9],
        'CH' => ['41', '0', '00', 9, 9], 'AT' => ['43', '0', '00', 6, 13],
        'SE' => ['46', '0', '00', 7, 10], 'NO' => ['47', '', '00', 8, 8],
        'DK' => ['45', '', '00', 8, 8], 'FI' => ['358', '0', '00', 5, 12],
        'PT' => ['351', '', '00', 9, 9], 'PL' => ['48', '', '00', 9, 9],
        'CZ' => ['420', '', '00', 9, 9], 'GR' => ['30', '', '00', 10, 10],
        'MX' => ['52', '', '00', 10, 10], 'BR' => ['55', '0', '00', 10, 11],
        'AR' => ['54', '0', '00', 10, 10], 'CL' => ['56', '', '00', 9, 9],
        'CO' => ['57', '', '00', 10, 10], 'ZA' => ['27', '0', '00', 9, 9],
        'IN' => ['91', '0', '00', 10, 10], 'SG' => ['65', '', '00', 8, 8],
        'HK' => ['852', '', '001', 8, 8], 'JP' => ['81', '0', '010', 9, 10],
        'KR' => ['82', '0', '00', 8, 10], 'PH' => ['63', '0', '00', 8, 10],
        'IL' => ['972', '0', '00', 8, 9], 'AE' => ['971', '0', '00', 8, 9],
    ];

    /** @return string[] the country letters we know, for a settings list */
    public static function countries()
    {
        return array_keys(self::$countries);
    }

    public static function callingCode($country)
    {
        $c = self::country($country);
        return $c[0];
    }

    private static function country($country)
    {
        $country = strtoupper((string) $country);
        return self::$countries[$country] ?? self::$countries['US'];
    }

    public static function digits($number)
    {
        return preg_replace('/\D+/', '', (string) $number);
    }

    /**
     * @return string the number as +country..., or '' when it is not a full phone number
     */
    public static function e164($number, $country)
    {
        $raw = trim((string) $number);
        $digits = self::digits($raw);
        if ($digits === '') {
            return '';
        }
        list($cc, $trunk, $intl, $min, $max) = self::country($country);
        if ($raw[0] === '+') {
            return self::plausible($digits) ? '+' . $digits : '';
        }
        foreach (array_unique([$intl, '00', '011']) as $prefix) {
            if ($prefix !== '' && strpos($digits, $prefix) === 0 && strlen($digits) - strlen($prefix) >= 10) {
                $rest = substr($digits, strlen($prefix));
                return self::plausible($rest) ? '+' . $rest : '';
            }
        }
        if ($cc === '1') {
            if (strlen($digits) === 11 && $digits[0] === '1') {
                $digits = substr($digits, 1);
            }
            return preg_match('/^[2-9]\d{2}[2-9]\d{6}$/', $digits) ? '+1' . $digits : '';
        }
        if ($trunk !== '' && strpos($digits, $trunk) === 0) {
            $national = substr($digits, strlen($trunk));
            return (strlen($national) >= $min && strlen($national) <= $max) ? '+' . $cc . $national : '';
        }
        if (strpos($digits, $cc) === 0) {
            $national = substr($digits, strlen($cc));
            if (strlen($national) >= $min && strlen($national) <= $max) {
                return '+' . $digits;
            }
        }
        return (strlen($digits) >= $min && strlen($digits) <= $max) ? '+' . $cc . $digits : '';
    }

    private static function plausible($digits)
    {
        if (strlen($digits) < 8 || strlen($digits) > 15 || $digits[0] === '0') {
            return false;
        }
        if ($digits[0] === '1') {
            return (bool) preg_match('/^1[2-9]\d{2}[2-9]\d{6}$/', $digits);
        }
        return true;
    }

    /**
     * A +country number written the way it is dialled from inside $country: the national form
     * for a number of that country, otherwise with the international prefix.
     */
    public static function national($e164, $country)
    {
        list($cc, $trunk, $intl) = self::country($country);
        $digits = self::digits($e164);
        if (strpos($digits, $cc) === 0) {
            return $trunk . substr($digits, strlen($cc));
        }
        return $intl . $digits;
    }

    /**
     * The number to dial for a call back.
     *
     * @param string $digits what the caller ID or the keypad gave
     * @param string $format asis (leave it), national, e164 (+country...), digits (country..., no plus)
     */
    public static function dialString($digits, $format, $country)
    {
        $e164 = $format === 'asis' ? '' : self::e164($digits, $country);
        if ($e164 === '') {
            return (string) $digits;
        }
        if ($format === 'national') {
            return self::national($e164, $country);
        }
        return $format === 'e164' ? $e164 : substr($e164, 1);
    }

    /**
     * Does $number fit an Asterisk dial pattern? X is 0-9, Z is 1-9, N is 2-9, [..] is a set,
     * "." is one or more of anything, "!" is none or more. A leading underscore is allowed.
     */
    public static function matches($number, $pattern)
    {
        $pattern = trim((string) $pattern);
        if ($pattern !== '' && $pattern[0] === '_') {
            $pattern = substr($pattern, 1);
        }
        if ($pattern === '') {
            return false;
        }
        $re = '';
        $len = strlen($pattern);
        for ($i = 0; $i < $len; $i++) {
            $ch = $pattern[$i];
            if ($ch === 'X' || $ch === 'x') {
                $re .= '[0-9]';
            } elseif ($ch === 'Z' || $ch === 'z') {
                $re .= '[1-9]';
            } elseif ($ch === 'N' || $ch === 'n') {
                $re .= '[2-9]';
            } elseif ($ch === '.') {
                $re .= '.+';
            } elseif ($ch === '!') {
                $re .= '.*';
            } elseif ($ch === '[') {
                $end = strpos($pattern, ']', $i);
                if ($end === false) {
                    return false;
                }
                $re .= '[' . preg_replace('/[^0-9A-Za-z*#\-]/', '', substr($pattern, $i + 1, $end - $i - 1)) . ']';
                $i = $end;
            } else {
                $re .= preg_quote($ch, '/');
            }
        }
        return (bool) preg_match('/^' . $re . '$/', (string) $number);
    }

    /**
     * @param string $patterns one pattern per line; an empty list allows everything
     */
    public static function matchesAny($number, $patterns)
    {
        $lines = array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string) $patterns)), 'strlen');
        if (!$lines) {
            return true;
        }
        foreach ($lines as $p) {
            if (self::matches($number, $p)) {
                return true;
            }
        }
        return false;
    }
}
