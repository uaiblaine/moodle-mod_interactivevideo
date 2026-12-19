# S511_list_unbounded.
BEGIN {
    $from = q~            if (count($tracks) >= self::MAX_TRACKS) {~;
    $to = q~            if (false) {~;
}
s/\Q$from\E/$to/;
