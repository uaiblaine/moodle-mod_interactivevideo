# PB07_far_expiry_accepted: A link that expires far in the future verifies.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if ($expiry <= $now || $expiry > $now + 2 * self::WINDOW) {
~;
    $to = q~        if ($expiry <= $now) {
~;
}
s/\Q$from\E/$to/;
