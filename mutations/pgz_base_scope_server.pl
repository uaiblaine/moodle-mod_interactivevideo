# PGZ_base_scope_server: The base content type declares it derives its own population.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~return 'rows';~;
    $to0 = q~return 'server';~;
}
s/\Q$from0\E/$to0/;
