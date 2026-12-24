# AU28_EMPTY_SECRET_SENT: a request goes out without a secret.
BEGIN {
    $from = q~if ($stored === '') {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
