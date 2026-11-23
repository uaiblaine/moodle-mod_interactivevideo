# PMI_EMBED_READER_ANY_HOST: The players' embed reader accepts an iframe on any host.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!servedBy(url.hostname, allowedHosts)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
