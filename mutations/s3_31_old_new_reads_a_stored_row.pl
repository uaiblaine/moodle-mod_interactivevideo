# S331_old_new_reads_a_stored_row.
BEGIN {
    $from = q~$instanceid = $new ? 0 :~;
    $to = q~$instanceid = false ? 0 :~;
}
s/\Q$from\E/$to/;
