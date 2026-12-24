# AU77_KEPT_SCORE_READS_AS_FULL: The better score a save leaves reads as all of a lowered worth.
BEGIN {
    $from = q~$keptshare === null ? null : max($keptshare, self::share_of_worth($completion) ?? 0.0)~;
    $to = q~null~;
}
s/\Q$from\E/$to/;
