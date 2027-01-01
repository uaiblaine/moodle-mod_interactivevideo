# PMK_EMBED_READER_NO_HOSTS: The players' embed reader accepts a call without hosts.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!Array.isArray(allowedHosts) || allowedHosts.length === 0) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
