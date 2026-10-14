# RE_timeended_unset_not_filled: Only lower a timeended the survivor has, never fill an empty one.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~(timeended IS NULL OR timeended = 0 OR timeended > :earliest)~;
    $to = q~(timeended > :earliest)~;
}
s/\Q$from\E/$to/;
