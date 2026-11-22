# WB_state_index_never_added: The state walk's index step adds nothing.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, 2026112024, 'interactivevideo');~;
    $to = q~        if (false) {
            $dbman->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, 2026112024, 'interactivevideo');~;
}
s/\Q$from\E/$to/;
