# AU60_LOWERED_XP_COUNTS: an interaction counts at the XP it was once worth.
BEGIN {
    $from = q~max(0.0, $xp - $counted)~;
    $to = q~0.0~;
}
s/\Q$from\E/$to/;
