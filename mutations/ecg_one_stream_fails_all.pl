# ECG_ONE_STREAM_FAILS_ALL: a stream that cannot be read fails the whole extraction.
BEGIN {
    $from = q~                    $status = self::STATUS_ERROR;
                    if (isset($kept[$stream['stream']])) {
                        $listed[] = $kept[$stream['stream']];
                    }
                    continue;~;
    $to = q~                    throw $e;~;
}
s/\Q$from\E/$to/;
