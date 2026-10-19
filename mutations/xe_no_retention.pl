# XE_no_retention: an expired export is still served.
BEGIN {
    $from = q~if ($file->get_timecreated() < time() - self::RETENTION) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
