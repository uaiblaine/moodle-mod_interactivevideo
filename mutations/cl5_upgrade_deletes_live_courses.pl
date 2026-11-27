# CL5_upgrade_deletes_live_courses: the upgrade step deletes every course's configuration, not only the orphans.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$DB->delete_records_select($table, $orphaned);~;
    $to = q~$DB->delete_records($table);~;
}
s/\Q$from\E/$to/;
