# ECV_LAST_RUN_NOT_TOLD: the task never says it is its last run, so the upload waits in the queue until it expires.
BEGIN {
    $from = q~        $lastrun = $this->get_attempts_available() <= 1;~;
    $to = q~        $lastrun = false;~;
}
s/\Q$from\E/$to/;
