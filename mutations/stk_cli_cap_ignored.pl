# STK_cli_cap_ignored: --max-windows is read and dropped.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'maxwindows' => (int) $maxwindows,~;
    $to = q~'maxwindows' => 0,~;
}
s/\Q$from\E/$to/;
