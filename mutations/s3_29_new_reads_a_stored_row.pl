# S329_new_reads_a_stored_row.
BEGIN {
    $from = q~$current = $new ? null :~;
    $to = q~$current = false ? null :~;
}
s/\Q$from\E/$to/;
