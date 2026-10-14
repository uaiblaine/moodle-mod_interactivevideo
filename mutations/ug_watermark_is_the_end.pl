# UG_watermark_is_the_end: The watermark is the resumed run's time, not the period's start.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~set_config('reconcile_lastrun', $start, 'mod_interactivevideo');~;
    $to = q~set_config('reconcile_lastrun', $now, 'mod_interactivevideo');~;
}
s/\Q$from\E/$to/;
