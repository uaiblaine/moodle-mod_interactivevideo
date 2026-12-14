BEGIN {
    $from = q~if (bunnystream::own_guid($stored) !== (string) $session->guid) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
