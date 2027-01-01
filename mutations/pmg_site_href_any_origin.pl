# PMG_SITE_HREF_ANY_ORIGIN: The shared check accepts an address of any origin.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (url.origin !== window.location.origin) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
