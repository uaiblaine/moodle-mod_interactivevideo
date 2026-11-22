# ECE_SIZE_IGNORED: a packet ffprobe says is over the sample limit is decoded and read as a cue.
BEGIN {
    $from = q~                || (is_numeric($packet['size'] ?? null) && (int) $packet['size'] > self::MAX_SAMPLE_BYTES)
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
