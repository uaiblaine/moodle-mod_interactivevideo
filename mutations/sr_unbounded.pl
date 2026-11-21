# SR_UNBOUNDED: no scan is ever the last one, so a failing scan is retried for as long as core runs the task.
BEGIN {
    $from = q~        $lastscan = $scanfailures + 1 >= self::SCAN_ATTEMPTS || $this->get_attempts_available() <= 1;~;
    $to = q~        $lastscan = false;~;
}
s/\Q$from\E/$to/;
