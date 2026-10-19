# PHC_selection_forgotten: The selection counted is the page's, forgetting rows of other pages.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~const count = serverSide ? selection.size : selectedRows.count();~;
    $to0 = q~const count = selectedRows.count();~;
}
s/\Q$from0\E/$to0/;
