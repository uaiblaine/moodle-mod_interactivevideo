# OXW_OEMBED_JSON_SHAPE_RELAYED: Treat no body as JSON-shaped, so what PHP cannot decode is relayed as it came.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return $body !== '' && ($body[0] === '{' || $body[0] === '[');~;
    $to = q~return false;~;
}
s/\Q$from\E/$to/;
