# SGR_save_log_unchecked: ajax.php save_log writes the log row of any type.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        // A server-graded type's report reads this row, so only its grader may write it.
        interactivevideo_util::require_client_writable_type((string) $item->type);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
