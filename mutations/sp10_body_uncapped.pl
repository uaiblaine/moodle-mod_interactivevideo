# SP10_body_uncapped: an answer of any size is relayed.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (strlen($body) > self::MAX_BYTES) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
