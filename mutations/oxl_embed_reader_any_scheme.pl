# OXL_EMBED_READER_ANY_SCHEME: The players' embed reader accepts an iframe address of any scheme.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (url.protocol !== 'https:') {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
