# AU08_UNREACHABLE_XP_COUNTS: the XP of an interaction out of reach counts in the grade.
BEGIN {
    $from = q~return max(0.0, $total - (float) self::sum_earned_xp($completiondetails, $gone));~;
    $to = q~return $total;~;
}
s/\Q$from\E/$to/;
