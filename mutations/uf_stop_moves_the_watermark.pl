# UF_stop_moves_the_watermark: A stopped run keeps no cursor and moves the watermark.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if ($summary['stopped']) {
            set_config(~;
    $to = q~        if (false) {
            set_config(~;
}
s/\Q$from\E/$to/;
