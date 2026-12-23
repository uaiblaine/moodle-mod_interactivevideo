# UP11_restore_keeps_the_last: a restore keeps the last row whatever it shows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($progress <= $stored) {~;
    $to = q~            if (false) {~;
}
s/\Q$from\E/$to/;
