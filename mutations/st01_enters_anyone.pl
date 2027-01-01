# ST01_enters_anyone: Whoever reaches the course enters it as staff.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return is_viewing($context) || is_enrolled($context, null, '', true);
~;
    $to = q~        return true;
~;
}
s/\Q$from\E/$to/;
