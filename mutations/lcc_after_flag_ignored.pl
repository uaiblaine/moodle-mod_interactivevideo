# LCC_after_flag_ignored: Read deletebeforecomplete once the activity is complete.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$flag = $completed ? 'deleteaftercomplete' : 'deletebeforecomplete';~;
    $to = q~$flag = 'deletebeforecomplete';~;
}
s/\Q$from\E/$to/;
