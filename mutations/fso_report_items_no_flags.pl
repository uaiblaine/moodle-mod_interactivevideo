# FSO_report_items_no_flags: The report's items block is encoded without the HEX flags.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~json_encode($allitems, $inlineflags)~;
    $to = q~json_encode($allitems)~;
}
s/\Q$from\E/$to/;
