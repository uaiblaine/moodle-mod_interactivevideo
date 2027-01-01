# RU_retry_list_ignored: The scheduled run never processes the retry list.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$after = self::process_retries($before, $report, $retried, $late);~;
    $to = q~$after = $before;~;
}
s/\Q$from\E/$to/;
