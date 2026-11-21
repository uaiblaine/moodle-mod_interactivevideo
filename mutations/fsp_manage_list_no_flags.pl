# FSP_manage_list_no_flags: The course list's block is encoded without the HEX flags.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~json_encode($list, $inlineflags)~;
    $to = q~json_encode($list)~;
}
s/\Q$from\E/$to/;
