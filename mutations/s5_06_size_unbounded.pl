# S506_size_unbounded.
BEGIN {
    $from = q~            && strlen($vtt) <= self::MAX_BYTES
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
