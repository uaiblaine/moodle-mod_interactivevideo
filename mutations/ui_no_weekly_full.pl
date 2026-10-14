# UI_no_weekly_full: Only the first run is ever full.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$full = $lastrun === 0 || $lastfull <= $now - self::FULL_SWEEP_INTERVAL;~;
    $to = q~$full = $lastrun === 0;~;
}
s/\Q$from\E/$to/;
