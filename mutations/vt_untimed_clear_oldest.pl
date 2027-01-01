# VT_untimed_clear_oldest: A tombstone without a time is read as the oldest clear.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~(float) $tombstone->timedeleted : INF;~;
    $to = q~(float) $tombstone->timedeleted : 0.0;~;
}
s/\Q$from\E/$to/;
