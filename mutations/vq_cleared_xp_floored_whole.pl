# VQ_cleared_xp_floored_whole: Every row's whole stored XP floors the merge, a cleared interaction's share included.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$fallbackxp = max($fallbackxp, (float) $row->xp - $charge);~;
    $to = q~$fallbackxp = max($fallbackxp, (float) $row->xp);~;
}
s/\Q$from\E/$to/;
