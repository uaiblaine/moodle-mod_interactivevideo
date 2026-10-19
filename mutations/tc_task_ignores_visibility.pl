# TC_task_ignores_visibility: a requester who cannot see the activity still gets the file.
BEGIN {
    $from = q~            || !$cminfo->uservisible
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
