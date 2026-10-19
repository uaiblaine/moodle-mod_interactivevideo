# PGN_none_ticked_is_everyone: Unticking every box of a status filter shows everyone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~            $this->conditions[] = '1 = 0';
~;
    $to0 = q~~;
}
s/\Q$from0\E/$to0/;
