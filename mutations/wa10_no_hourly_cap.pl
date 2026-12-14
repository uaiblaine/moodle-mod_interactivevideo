BEGIN {
    $from = q~if ($recent >= self::SESSIONS_PER_HOUR) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
