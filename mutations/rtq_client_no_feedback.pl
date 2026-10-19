# RTQ_client_no_feedback: a click shows nothing until the export ends.
BEGIN {
    $from = q~    setBusy(ui, true);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
