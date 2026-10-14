# UH_cursor_ignored: The next run ignores the stored cursor.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (is_array($state) && isset(~;
    $to = q~if (false && is_array($state) && isset(~;
}
s/\Q$from\E/$to/;
