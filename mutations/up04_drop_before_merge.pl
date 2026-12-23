# UP04_drop_before_merge: a missing index stops the step.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    if ($dbman->index_exists($table, $index)) {
        $dbman->drop_index($table, $index);
    }
~;
    $to = q~    $dbman->drop_index($table, $index);
~;
}
s/\Q$from\E/$to/;
