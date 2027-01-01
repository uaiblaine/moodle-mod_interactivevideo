# PB06_expired_accepted: An expired link still verifies.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if ($expiry <= $now || $expiry > $now + 2 * self::WINDOW) {
~;
    $to = q~        if ($expiry > $now + 2 * self::WINDOW) {
~;
}
s/\Q$from\E/$to/;
