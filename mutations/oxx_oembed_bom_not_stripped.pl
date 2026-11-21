# OXX_OEMBED_BOM_NOT_STRIPPED: Take a body with a byte order mark in front of its brace for a page.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return ltrim($body, "\xEF\xBB\xBF \t\n\r\v\f");~;
    $to = q~return ltrim($body, " \t\n\r\v\f");~;
}
s/\Q$from\E/$to/;
