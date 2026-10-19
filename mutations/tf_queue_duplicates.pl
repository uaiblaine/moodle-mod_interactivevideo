# TF_queue_duplicates: a second click queues a second export.
BEGIN {
    $from = q~queue_adhoc_task($task, true)~;
    $to = q~queue_adhoc_task($task, false)~;
}
s/\Q$from\E/$to/;
