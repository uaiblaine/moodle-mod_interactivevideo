# PMH_SITE_HREF_ANY_SCHEME: The shared check accepts an address of any scheme.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (url.protocol !== 'http:' && url.protocol !== 'https:') {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
