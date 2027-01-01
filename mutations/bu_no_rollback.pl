# BU_NO_ROLLBACK: the rows of a failed import stay.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $transaction->rollback($e);
~;
    $to = q~            $transaction->allow_commit();
            throw $e;
~;
}
s/\Q$from\E/$to/;
