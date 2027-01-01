# PF_UNPACKED_SERVED: the transient import area is served like an interaction's own.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'itext3', 'asset'];~;
    $to = q~'itext3', 'asset', 'unpacked'];~;
}
s/\Q$from\E/$to/;
