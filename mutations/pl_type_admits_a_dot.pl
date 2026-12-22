# PL_type_admits_a_dot: the loader admits one more character than a plain name has.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~const TYPE = /^[a-z0-9_]+$/;~;
    $to = q~const TYPE = /^[a-z0-9_.]+$/;~;
}
s/\Q$from\E/$to/;
