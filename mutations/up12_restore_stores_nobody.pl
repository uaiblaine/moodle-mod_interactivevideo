# UP12_restore_stores_nobody: a restore stores the progress of a user it could not map.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!$data->userid) {
            // A user this restore could not map~;
    $to = q~        if (false) {
            // A user this restore could not map~;
}
s/\Q$from\E/$to/;
