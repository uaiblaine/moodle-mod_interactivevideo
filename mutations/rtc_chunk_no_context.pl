# RTC_chunk_no_context: a caller who may not enter the course reads the export.
BEGIN {
    $from = q~self::validate_context($context);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
