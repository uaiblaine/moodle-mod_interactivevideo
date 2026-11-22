# WA_state_index_unguarded: The state walk's index step adds the index whether it exists or not.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, 2026112024, 'interactivevideo');~;
    $to = q~        $dbman->add_index($table, $index);

        upgrade_mod_savepoint(true, 2026112024, 'interactivevideo');~;
}
s/\Q$from\E/$to/;
