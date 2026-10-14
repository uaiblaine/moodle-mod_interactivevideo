# SGW_projection_reroutes: A projection may rewrite the fields that route the row.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if (property_exists($stored, $field)) {~;
    $to = q~            if (false) {~;
}
s/\Q$from\E/$to/;
