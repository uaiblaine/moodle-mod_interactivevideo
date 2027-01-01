# PB02_public_open: The public area is served without a session or a signature.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        } else if ($signed !== true) {
~;
    $to = q~        } else if ($filearea !== 'public') {
~;
}
s/\Q$from\E/$to/;
