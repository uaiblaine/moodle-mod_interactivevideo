# RW_failures_not_queued: A run's failures never reach the retry list.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~self::write_retry_list($store, self::merge_retry_lists(self::read_retry_list($store), $summary['retry']));
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
