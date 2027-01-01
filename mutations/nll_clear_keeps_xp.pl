# NLL_clear_keeps_xp: A clear leaves the interaction's XP in the total.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$completion->xp = max($remainingxp, (float) $completion->xp - $removedxp, 0.0);~;
    $to = q~$completion->xp = (float) $completion->xp;~;
}
s/\Q$from\E/$to/;
