# US_cursor_after_window: A mid-window stop resumes after the whole window.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return $firstrow > 0 ? self::position($window[$firstrow - 1]) : $from;~;
    $to = q~return self::position(end($window));~;
}
s/\Q$from\E/$to/;
