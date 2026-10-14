# RD_timeended_raised: Let the merge raise a timeended instead of lowering it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~OR timeended > :earliest)~;
    $to = q~OR timeended < :earliest)~;
}
s/\Q$from\E/$to/;
