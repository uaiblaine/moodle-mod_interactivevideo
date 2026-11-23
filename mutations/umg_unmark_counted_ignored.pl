# UMG_unmark_counted_ignored: deleteaftercomplete offers the un-mark of a counted interaction of an incomplete activity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$counted = function (): bool {
            return true;~;
    $to = q~$counted = function (): bool {
            return false;~;
}
s/\Q$from\E/$to/;
