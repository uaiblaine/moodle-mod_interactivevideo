# CDC_clear_marker_kept: Store a posted deleted and timedeleted.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~unset($detail->deleted, $detail->timedeleted);~;
    $to = q~// Markers kept.~;
}
s/\Q$from\E/$to/;
