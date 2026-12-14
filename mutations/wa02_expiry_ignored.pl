BEGIN {
    $from = q~if (self::now() > (int) $session->timeexpires) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
