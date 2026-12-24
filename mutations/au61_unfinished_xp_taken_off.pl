# AU61_UNFINISHED_XP_TAKEN_OFF: the XP of a detail that is not in the total is taken off it.
BEGIN {
    $from = q~self::sum_earned_xp([$detail], $completeditems)~;
    $to = q~self::sum_earned_xp([$detail], [$id])~;
}
s/\Q$from\E/$to/;
