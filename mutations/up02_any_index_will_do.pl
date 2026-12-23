# UP02_any_index_will_do: the step takes the non-unique index for the unique one, as index_exists() does.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($index['unique'] && $index['columns'] === ['cmid', 'userid']) {~;
    $to = q~if ($index['columns'] === ['cmid', 'userid']) {~;
}
s/\Q$from\E/$to/;
