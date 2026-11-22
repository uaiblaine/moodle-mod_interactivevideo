# STG_migration_drops_cursor: The migration loses the cursor and the watermarks.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                $store->set($name, (string) $config[$key]);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
