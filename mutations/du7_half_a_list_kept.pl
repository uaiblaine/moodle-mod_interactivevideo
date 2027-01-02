# DU7_half_a_list_kept: the activities created before a failure are kept.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    $transaction->rollback($reason);
~;
    $to = q~                    $transaction->allow_commit();
~;
}
s/\Q$from\E/$to/;
