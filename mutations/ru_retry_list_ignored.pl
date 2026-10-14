# RU_retry_list_ignored: The scheduled run never processes the retry list.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$retry = self::process_retries(self::read_retry_list(), $report, $retried, $late);~;
    $to = q~$retry = self::read_retry_list();~;
}
s/\Q$from\E/$to/;
