# TD_task_no_capability: a requester without viewreport still gets the file.
BEGIN {
    $from = q~            || !has_capability('mod/interactivevideo:viewreport', $context)
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
