# S507_signature_unchecked.
BEGIN {
    $from = q~            && preg_match(self::SIGNATURE, $vtt) === 1
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
