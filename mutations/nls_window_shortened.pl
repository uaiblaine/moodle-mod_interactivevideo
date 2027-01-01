# NLS_window_shortened: A viewer's end may cut interactions off.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            || (float) $end < $lastinteraction
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
