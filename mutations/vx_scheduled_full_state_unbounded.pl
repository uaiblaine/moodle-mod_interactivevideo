# VX_scheduled_full_state_unbounded: A scheduled full sweep's state pass walks every row again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return $lastfull > 0 ? max(0, $lastfull - self::WATERMARK_OVERLAP) : 0;~;
    $to = q~return 0;~;
}
s/\Q$from\E/$to/;
