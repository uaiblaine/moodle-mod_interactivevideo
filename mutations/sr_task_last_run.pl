# SR_TASK_LAST_RUN: the task's own last run is not a last scan, so it ends with the upload still processing.
BEGIN {
    $from = q~        $lastscan = $scanfailures + 1 >= self::SCAN_ATTEMPTS || $this->get_attempts_available() <= 1;~;
    $to = q~        $lastscan = $scanfailures + 1 >= self::SCAN_ATTEMPTS;~;
}
s/\Q$from\E/$to/;
