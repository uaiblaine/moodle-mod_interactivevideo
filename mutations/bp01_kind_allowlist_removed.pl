# bp01_kind_allowlist_removed: Let poster_target() take any kind the request names.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~throw new \invalid_parameter_exception('kind');~;
    $to = q~null;~;
}
s/\Q$from\E/$to/;
