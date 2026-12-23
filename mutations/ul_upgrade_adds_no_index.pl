# UL_upgrade_adds_no_index: The upgrade step forgets the composite index.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $index = new xmldb_index('timemodifiedid', XMLDB_INDEX_NOTUNIQUE, ['timemodified', 'id']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
~;
    $to = q~        $index = new xmldb_index('timemodifiedid', XMLDB_INDEX_NOTUNIQUE, ['timemodified', 'id']);
~;
}
s/\Q$from\E/$to/;
