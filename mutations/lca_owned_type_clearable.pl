# LCA_owned_type_clearable: Let a learner clear an interaction of a type that owns its log rows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (static::is_log_owned_type((string) $item->type)) {~;
    $to = q~if (false && static::is_log_owned_type((string) $item->type)) {~;
}
s/\Q$from\E/$to/;
