# UA_cli_alias_unchecked: --cmid and --instanceid may disagree.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($instanceid && $alias && $instanceid !== $alias) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
