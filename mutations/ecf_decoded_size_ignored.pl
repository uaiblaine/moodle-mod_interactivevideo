# ECF_DECODED_SIZE_IGNORED: a packet over the sample limit with no printed size is read as a cue.
BEGIN {
    $from = q~            if (strlen($data) > self::MAX_SAMPLE_BYTES) {
                continue;
            }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
