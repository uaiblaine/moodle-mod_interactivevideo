# ECR_DEADLINE_IGNORED: every caption stream is read however long the extraction has run.
BEGIN {
    $from = q~                if ($left <= 0) {
                    // Out of time: the streams not read yet are lost this time, and read again in a day.
                    $status = self::STATUS_ERROR;
                    break;
                }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
