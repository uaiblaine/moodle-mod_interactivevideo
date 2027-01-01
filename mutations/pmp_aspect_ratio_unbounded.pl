# PMP_ASPECT_RATIO_UNBOUNDED: The ratio helper returns a ratio of a zero or non-numeric size.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    if (width <= 0 || height <= 0) {
        return null;
    }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
