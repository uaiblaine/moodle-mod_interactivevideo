# RC_timeended_not_merged: Leave timeended as the survivor had it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($timeended > 0) {~;
    $to = q~            if (false) {~;
}
s/\Q$from\E/$to/;
