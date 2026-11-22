# ECJ_TIMESTAMP_UNCLAMPED: a time the file gives is written unbounded, and overflows the milliseconds.
BEGIN {
    $from = q~        $seconds = is_nan($seconds) ? 0.0 : min(max(0.0, $seconds), self::MAX_SECONDS);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
