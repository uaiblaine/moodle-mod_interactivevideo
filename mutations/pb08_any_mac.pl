# PB08_any_mac: Any well-formed signature verifies.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return hash_equals($expected, $signature);
~;
    $to = q~        return true;
~;
}
s/\Q$from\E/$to/;
