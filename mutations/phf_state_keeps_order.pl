# PHF_state_keeps_order: A saved order on a column the server cannot sort is kept.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~                state.order = (state.order || []).filter((entry) => serverSide.isOrderable(entry[0]));
~;
    $to0 = q~~;
}
s/\Q$from0\E/$to0/;
