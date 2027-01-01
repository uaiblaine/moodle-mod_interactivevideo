# GIH_window_negative_start: the window check accepts a negative start or end.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!is_finite($value) || $value < 0 || ~;
    $to = q~if (!is_finite($value) || ~;
}
s/\Q$from\E/$to/;
