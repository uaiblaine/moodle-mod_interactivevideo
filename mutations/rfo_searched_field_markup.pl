# RFO_searched_field_markup: the text DataTables searches, and parses as HTML, is a learner's field unescaped.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~['display', 'filter'].includes(type)~;
    $to = q~type === 'display'~;
}
s/\Q$from\E/$to/;
