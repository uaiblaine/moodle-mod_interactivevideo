# r401_missing_unlisted: Leave the outcome missing out of the list the player may be told, so it reads unknown.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'failed', 'missing', 'unknown']~;
    $to = q~'failed', 'unknown']~;
}
s/\Q$from\E/$to/;
