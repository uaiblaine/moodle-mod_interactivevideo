# UP10_restore_keeps_the_first: a restore keeps the first row whatever it shows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($progress <= $stored) {~;
    $to = q~            if (true) {~;
}
s/\Q$from\E/$to/;
