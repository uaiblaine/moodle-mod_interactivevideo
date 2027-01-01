# NMM_refused_unmark_goes_on: The player goes on to the clear after a refused un-mark.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'automatic', {}, false) === false) {~;
    $to = q~'automatic', {}, false) === null) {~;
}
s/\Q$from\E/$to/;
