# Q_scope_any_context: Accept a content bank item from any context.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return in_array((int) $contextid, $reachable, true);~;
    $to = q~        return true;~;
}
s/\Q$from\E/$to/;
