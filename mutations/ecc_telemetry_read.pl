# ECC_TELEMETRY_READ: every listed stream is kept, so the video, telemetry and timecode packets are dumped.
BEGIN {
    $from = q~            if ($codec === '' || isset($kept[(int) $stream['index']])) {~;
    $to = q~            if (isset($kept[(int) $stream['index']])) {~;
}
s/\Q$from\E/$to/;
