# VWA_skip_floor_ignored: A viewer's end may fall inside a skip segment.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$lastinteraction = max($lastinteraction, (float) $skipend);~;
    $to = q~// Skip end ignored.~;
}
s/\Q$from\E/$to/;
