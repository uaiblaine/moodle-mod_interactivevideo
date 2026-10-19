# PGQ_options_not_exact: A selected option matches as a substring: Red finds Dark red.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~        if ($exact) {~;
    $to0 = q~        if (false) {~;
}
s/\Q$from0\E/$to0/;
