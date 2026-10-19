# PGG_sort_interpolated: A sort name outside the allowlist goes into the ORDER BY.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~$terms = $sortable[$column] ?? $sortable[self::DEFAULT_ORDER];~;
    $to0 = q~$terms = $sortable[$column] ?? [$column];~;
}
s/\Q$from0\E/$to0/;
