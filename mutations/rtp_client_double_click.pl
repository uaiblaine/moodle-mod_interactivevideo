# RTP_client_double_click: a second click starts a second export.
BEGIN {
    $from = q~    if (state.busy) {
        return;
    }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
