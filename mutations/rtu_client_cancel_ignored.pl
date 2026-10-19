# RTU_client_cancel_ignored: Cancel does not stop the chunks.
BEGIN {
    $from = q~        if (state.cancelled) {
            return;
        }
        if (!writer) {~;
    $to = q~        if (!writer) {~;
}
s/\Q$from\E/$to/;
