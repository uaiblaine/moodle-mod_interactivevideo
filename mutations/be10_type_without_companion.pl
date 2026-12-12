# be10_type_without_companion: Offer the Bunny type without the companion.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (self::available() && !in_array('bunnystream', $types, true)) {~;
    $to = q~        if (!in_array('bunnystream', $types, true)) {~;
}
s/\Q$from\E/$to/;
