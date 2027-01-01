# NLM_clear_zeroes_legacy_xp: A clear recomputes the total from the details alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$completion->xp = max($remainingxp, (float) $completion->xp - $removedxp, 0.0);~;
    $to = q~$completion->xp = $remainingxp;~;
}
s/\Q$from\E/$to/;
