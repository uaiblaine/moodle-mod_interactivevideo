# AU31_RECORDING_NOT_SCANNED: a recording is stored unscanned.
BEGIN {
    $from = q~        self::scan($content, $filename);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
