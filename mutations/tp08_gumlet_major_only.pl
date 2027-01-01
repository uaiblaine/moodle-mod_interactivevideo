# TP08_gumlet_major_only: The Gumlet SDK follows the latest release of its major version.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~@gumlet/player.js@3.0.11/~;
    $to = q~@gumlet/player.js@3/~;
}
s/\Q$from\E/$to/;
