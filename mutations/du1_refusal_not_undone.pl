# DU1_refusal_not_undone: a refused list leaves the course module its caller made.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        interactivevideo_dndupload_undo($uploadinfo, $transaction, $e);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
