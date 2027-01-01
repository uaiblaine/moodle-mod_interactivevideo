# VP_merge_unions_cleared: The merge reads a tombstone as one more detail and unions its interaction back.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (empty($detail->deleted)) {
                        $live[$id][] =~;
    $to = q~if (true) {
                        $live[$id][] =~;
}
s/\Q$from\E/$to/;
