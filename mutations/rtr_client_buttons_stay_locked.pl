# RTR_client_buttons_stay_locked: the buttons stay disabled after an export.
BEGIN {
    $from = q~        setBusy(ui, false);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
