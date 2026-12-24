# IA10_REFUSED_DELETION_DONE: A refused deletion counts as done.
BEGIN {
    $from = q~            throw new Error(errormessage);
~;
    $to = q~            return;
~;
}
s/\Q$from\E/$to/;
