# VB_retry_not_checkpointed: The failures of finished windows are kept only at the end of the run.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                self::write_retry_list($store, self::merge_retry_lists(self::read_retry_list($store), $failed));
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
