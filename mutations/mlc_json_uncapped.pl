# MLC_JSON_UNCAPPED: a JSON answer of any size is cached and relayed.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return strlen($body) <= self::JSON_MAX_BYTES && oembed_html::clean_response($body) !== '';~;
    $to = q~        return oembed_html::clean_response($body) !== '';~;
}
s/\Q$from\E/$to/;
