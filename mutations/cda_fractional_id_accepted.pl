# CDA_fractional_id_accepted: Accept a detail id that is not an integer.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~|| $id !== (string) $detail->id~;
    $to = q~~;
}
s/\Q$from\E/$to/;
