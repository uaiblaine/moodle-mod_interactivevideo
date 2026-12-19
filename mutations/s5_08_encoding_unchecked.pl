# S508_encoding_unchecked.
BEGIN {
    $from = q~            && preg_match(self::SIGNATURE, $vtt) === 1
            && mb_check_encoding($vtt, 'UTF-8');~;
    $to = q~            && preg_match(self::SIGNATURE, $vtt) === 1;~;
}
s/\Q$from\E/$to/;
