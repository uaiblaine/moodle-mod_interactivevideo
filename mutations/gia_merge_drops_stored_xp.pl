# GIA_merge_drops_stored_xp: a merge takes the details' sum whenever one carries an xp, below the stored XP.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $keep->xp = max($earnedxp, $fallbackxp);~;
    $to = q~            $keep->xp = $earnedxp > 0 ? $earnedxp : $fallbackxp;~;
}
s/\Q$from\E/$to/;
