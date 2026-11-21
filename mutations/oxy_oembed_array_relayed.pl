# OXY_OEMBED_ARRAY_RELAYED: Treat a top-level array as no JSON, so it is relayed as it came.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~|| $body[0] === '[');~;
    $to = q~|| false);~;
}
s/\Q$from\E/$to/;
