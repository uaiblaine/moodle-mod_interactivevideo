# VO_cursor_restarts_the_passes: A cursor walks the passes before its own again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$at = $resume ? array_search($resume['pass'], $passes, true) : false;~;
    $to = q~$at = false;~;
}
s/\Q$from\E/$to/;
