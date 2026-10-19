# GG_client_requests_anyway: the report requests rows the server will refuse.
BEGIN {
    $from = q~    if (access.toolarge) {~;
    $to = q~    if (false) {~;
}
s/\Q$from\E/$to/;
