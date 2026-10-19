# PHB_selection_uncapped: The bulk delete is offered for any number of selected rows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~if (count > 0 && count <= 20) {~;
    $to0 = q~if (count > 0) {~;
}
s/\Q$from0\E/$to0/;
