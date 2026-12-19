# S510_code_twice.
BEGIN {
    $from = q~            if (!is_string($code) || !preg_match(self::CODE, $code) || isset($tracks[$code])) {~;
    $to = q~            if (!is_string($code) || !preg_match(self::CODE, $code)) {~;
}
s/\Q$from\E/$to/;
