# S311_restore_shares_the_row.
BEGIN {
    $from = q~$source->restored(clone $instance,~;
    $to = q~$source->restored($instance,~;
}
s/\Q$from\E/$to/;
