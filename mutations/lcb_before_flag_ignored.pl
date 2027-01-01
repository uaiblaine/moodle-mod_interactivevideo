# LCB_before_flag_ignored: Read deleteaftercomplete before the activity is complete.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$flag = $completed ? 'deleteaftercomplete' : 'deletebeforecomplete';~;
    $to = q~$flag = 'deleteaftercomplete';~;
}
s/\Q$from\E/$to/;
