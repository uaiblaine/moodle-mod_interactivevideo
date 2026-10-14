# RG_lastviewed_not_filled: Never fill an empty resume point.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($lastviewed > 0) {~;
    $to = q~            if (false) {~;
}
s/\Q$from\E/$to/;
