# PHH_interaction_sorts_markup: An interaction column sorts by its cell markup.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~                        return interactionSortValue(row, itemid);
~;
    $to0 = q~~;
}
s/\Q$from0\E/$to0/;
