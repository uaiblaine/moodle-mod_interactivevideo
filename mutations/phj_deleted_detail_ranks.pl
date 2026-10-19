# PHJ_deleted_detail_ranks: A deleted detail sorts by its old value.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~if (!detail || detail.deleted) {~;
    $to0 = q~if (!detail) {~;
}
s/\Q$from0\E/$to0/;
