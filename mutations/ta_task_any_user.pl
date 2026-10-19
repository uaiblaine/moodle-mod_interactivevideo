# TA_task_any_user: the task answers for whoever runs it.
BEGIN {
    $from = q~if (!$userid || (int) $USER->id !== $userid) {~;
    $to = q~if (!$userid) {~;
}
s/\Q$from\E/$to/;
