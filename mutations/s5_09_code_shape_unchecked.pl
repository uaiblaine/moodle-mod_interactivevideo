# S509_code_shape_unchecked.
BEGIN {
    $from = q~            if (!is_string($code) || !preg_match(self::CODE, $code) || isset($tracks[$code])) {~;
    $to = q~            if (!is_string($code) || isset($tracks[$code])) {~;
}
s/\Q$from\E/$to/;
