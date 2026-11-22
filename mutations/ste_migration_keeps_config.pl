# STE_migration_keeps_config: The migration leaves the old config keys behind.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                unset_config($key, 'mod_interactivevideo');
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
