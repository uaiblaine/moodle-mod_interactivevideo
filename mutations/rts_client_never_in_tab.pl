# RTS_client_never_in_tab: every export goes to the endpoint, which refuses a large one.
BEGIN {
    $from = q~if (form.dataset.tabexport === '1') {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
