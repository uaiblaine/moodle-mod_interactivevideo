# ECA_PACKETS_UNCAPPED: a stream's run dumps every packet the sample table names.
BEGIN {
    $from = q~                '-read_intervals', '%+#' . self::MAX_PACKETS,
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
