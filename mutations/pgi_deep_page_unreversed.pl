# PGI_deep_page_unreversed: A page read backwards is not turned round.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~            $records = array_reverse($records, true);
~;
    $to0 = q~~;
}
s/\Q$from0\E/$to0/;
