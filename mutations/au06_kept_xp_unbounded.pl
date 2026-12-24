# AU06_KEPT_XP_UNBOUNDED: the kept XP can exceed what the interaction is worth by then.
BEGIN {
    $from = q~? min(max((float) $detail->overriddenXp, 0.0), $max)~;
    $to = q~? (float) $detail->overriddenXp~;
}
s/\Q$from\E/$to/;
