# CP_SOURCE_LINK_KEPT: an interaction whose item was not copied keeps the source course's item.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!$copied) {
~;
    $to = q~        if (false) {
~;
}
s/\Q$from\E/$to/;
