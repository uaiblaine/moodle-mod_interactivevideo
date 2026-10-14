# RR_newest_is_oldest: The newest log helper returns the oldest.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$params, 'timemodified DESC, id DESC', '*', 0, 1);~;
    $to = q~$params, 'id ASC', '*', 0, 1);~;
}
s/\Q$from\E/$to/;
