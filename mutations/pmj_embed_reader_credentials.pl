# PMJ_EMBED_READER_CREDENTIALS: The players' embed reader accepts an address with a user name or password.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (url.username !== '' || url.password !== '') {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
