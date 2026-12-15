# r408_removed_unmapped: Leave the player's missing outcome without its own sentence.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    ['missing', 'bunnystream_removed'],~;
    $to = q~~;
}
s/\Q$from\E/$to/;
