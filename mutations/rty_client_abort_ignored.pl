# RTY_client_abort_ignored: Cancel leaves the server stream running.
BEGIN {
    $from = q~        state.controller.abort();
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
