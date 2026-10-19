# RTT_client_saves_a_page: an error or login page is saved as the export.
BEGIN {
    $from = q~if (!response.ok || !/^\s*attachment/i.test(disposition)) {~;
    $to = q~if (!response.ok) {~;
}
s/\Q$from\E/$to/;
