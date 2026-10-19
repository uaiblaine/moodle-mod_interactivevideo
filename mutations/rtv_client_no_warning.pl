# RTV_client_no_warning: a file that needs a lot of memory is built without a warning.
BEGIN {
    $from = q~if (bytes > MEMORY_WARNING_BYTES && !(await confirmLarge(ui, state, total, bytes))) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
